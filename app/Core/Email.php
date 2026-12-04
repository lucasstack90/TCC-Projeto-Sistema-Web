<?php

namespace Core;

use RuntimeException;

/**
 * Envio de e-mail por SMTP, sem biblioteca externa (bloco "email" do config).
 *
 *   Email::enviar('pessoa@gmail.com', 'Assunto', "Texto da mensagem");
 *
 * Fala o protocolo SMTP direto pelo socket: EHLO, STARTTLS (porta 587) ou SSL
 * (porta 465), AUTH LOGIN, MAIL FROM, RCPT TO, DATA. O certificado do servidor
 * é conferido (padrão do PHP/OpenSSL). A mensagem vai em texto puro, UTF-8,
 * codificada em base64 (acentos chegam certos em qualquer leitor de e-mail).
 *
 * Sem "host" configurado nada sai do computador: em 'dev' a mensagem é gravada
 * em storage/emails/ (para testar o fluxo no XAMPP); em 'prod' é um erro.
 * Lança RuntimeException se não conseguir enviar.
 */
final class Email
{
    /** @var resource|null */
    private $conexao = null;

    public static function configurado(): bool
    {
        return trim((string) Config::get('email.host', '')) !== '';
    }

    public static function enviar(string $para, string $assunto, string $texto): void
    {
        $para = trim($para);
        if (!filter_var($para, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $para)) {
            throw new RuntimeException('Destinatário inválido.');
        }
        $cfg = (array) Config::get('email', []);
        $remetente = trim((string) (($cfg['remetente'] ?? '') ?: ($cfg['usuario'] ?? '')));
        $mensagem = self::montar($remetente ?: 'nao-responda@pawsafe.local', (string) ($cfg['nome'] ?? 'PAWSAFE'), $para, $assunto, $texto);

        if (!self::configurado()) {
            if (Config::get('app.ambiente') === 'prod') {
                throw new RuntimeException('E-mail não configurado (config.php, bloco "email").');
            }
            self::gravarParaTeste($para, $mensagem);
            return;
        }
        if (!filter_var($remetente, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Remetente do e-mail inválido (config.php, "email.remetente").');
        }
        (new self())->smtp($cfg, $remetente, $para, $mensagem);
    }

    // ------------------------------------------------------------------
    // Mensagem
    // ------------------------------------------------------------------

    private static function cabecalho(string $texto): string
    {
        return '=?UTF-8?B?' . base64_encode($texto) . '?=';
    }

    private static function montar(string $de, string $nome, string $para, string $assunto, string $texto): string
    {
        $dominio = substr(strrchr($de, '@') ?: '@pawsafe.local', 1);
        $linhas = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . self::cabecalho($nome) . " <{$de}>",
            "To: <{$para}>",
            'Subject: ' . self::cabecalho($assunto),
            'Message-ID: <' . bin2hex(random_bytes(12)) . "@{$dominio}>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
        ];
        $corpo = rtrim(chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $texto)), 76, "\r\n"));
        return implode("\r\n", $linhas) . "\r\n\r\n" . $corpo . "\r\n";
    }

    /** Modo de teste ('dev' sem SMTP): grava o .eml para conferir o conteúdo. */
    private static function gravarParaTeste(string $para, string $mensagem): void
    {
        $pasta = App::raiz() . '/storage/emails';
        if (!is_dir($pasta) && !@mkdir($pasta, 0775, true)) {
            throw new RuntimeException('Não foi possível criar storage/emails.');
        }
        $nome = date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '-' . preg_replace('/[^a-z0-9.@_-]/i', '_', $para) . '.eml';
        if (@file_put_contents("{$pasta}/{$nome}", $mensagem) === false) {
            throw new RuntimeException('Não foi possível gravar o e-mail de teste em storage/emails.');
        }
        error_log("[PAWSAFE] E-mail não configurado: mensagem para {$para} gravada em storage/emails/{$nome}");
    }

    // ------------------------------------------------------------------
    // Protocolo SMTP
    // ------------------------------------------------------------------

    private function smtp(array $cfg, string $de, string $para, string $mensagem): void
    {
        $host = (string) $cfg['host'];
        $porta = (int) ($cfg['porta'] ?? 587);
        $seguranca = strtolower((string) ($cfg['seguranca'] ?? 'tls'));
        $timeout = (int) ($cfg['timeout'] ?? 15);

        $endereco = ($seguranca === 'ssl' ? 'ssl://' : 'tcp://') . "{$host}:{$porta}";
        $contexto = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true]]);
        $conexao = @stream_socket_client($endereco, $erroNum, $erroTexto, $timeout, STREAM_CLIENT_CONNECT, $contexto);
        if (!$conexao) {
            throw new RuntimeException("Não foi possível conectar ao servidor de e-mail {$host}:{$porta} ({$erroTexto}).");
        }
        $this->conexao = $conexao;
        stream_set_timeout($conexao, $timeout);

        try {
            $this->esperar(220);
            $eu = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['SERVER_NAME'] ?? '')) ?: 'localhost';
            $recursos = $this->comando("EHLO {$eu}", 250);

            if ($seguranca === 'tls') {
                if (stripos($recursos, 'STARTTLS') === false) {
                    throw new RuntimeException('O servidor de e-mail não oferece STARTTLS.');
                }
                $this->comando('STARTTLS', 220);
                if (!stream_socket_enable_crypto($conexao, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new RuntimeException('Falha ao iniciar a conexão segura (TLS) com o servidor de e-mail.');
                }
                $this->comando("EHLO {$eu}", 250);
            }

            $usuario = (string) ($cfg['usuario'] ?? '');
            if ($usuario !== '') {
                $this->comando('AUTH LOGIN', 334);
                $this->comando(base64_encode($usuario), 334);
                $this->comando(base64_encode((string) ($cfg['senha'] ?? '')), 235, 'usuário ou senha do e-mail recusados');
            }

            $this->comando("MAIL FROM:<{$de}>", 250);
            $this->comando("RCPT TO:<{$para}>", [250, 251]);
            $this->comando('DATA', 354);
            // Linha que começa com "." ganha outro "." (regra do SMTP); o corpo em base64 nunca tem, mas o cabeçalho poderia.
            $dados = preg_replace('/^\./m', '..', $mensagem);
            $this->comando($dados . "\r\n.", 250);
            $this->escrever('QUIT');
        } finally {
            fclose($conexao);
            $this->conexao = null;
        }
    }

    private function escrever(string $linha): void
    {
        if (@fwrite($this->conexao, $linha . "\r\n") === false) {
            throw new RuntimeException('A conexão com o servidor de e-mail caiu.');
        }
    }

    /** Lê a resposta (pode ter várias linhas: "250-..." até "250 ..."). */
    private function esperar(int|array $codigos, string $dica = ''): string
    {
        $resposta = '';
        while (($linha = fgets($this->conexao, 1024)) !== false) {
            $resposta .= $linha;
            if (strlen($linha) < 4 || $linha[3] === ' ') {
                break;
            }
        }
        $codigo = (int) substr($resposta, 0, 3);
        if (!in_array($codigo, (array) $codigos, true)) {
            $motivo = $dica !== '' ? " ({$dica})" : '';
            throw new RuntimeException('Servidor de e-mail recusou' . $motivo . ': ' . trim($resposta ?: 'sem resposta'));
        }
        return $resposta;
    }

    private function comando(string $linha, int|array $codigos, string $dica = ''): string
    {
        $this->escrever($linha);
        return $this->esperar($codigos, $dica);
    }
}
