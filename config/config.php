<?php

/**
 * PAWSAFE — Configuração central do sistema.
 *
 * Este é o único lugar com as credenciais do banco e os ajustes do ambiente.
 * No XAMPP padrão o MySQL usa o usuário "root" sem senha; se você definir uma
 * senha, altere apenas aqui.
 *
 * Em produção, prefira ler estes valores de variáveis de ambiente (getenv)
 * para não deixar senha no código.
 */

return [

    // Nome e ambiente do sistema.
    'app' => [
        'nome'      => 'PAWSAFE',
        // 'dev' mostra os erros na tela; 'prod' esconde e grava em storage/logs.
        'ambiente'  => getenv('PAWSAFE_ENV') ?: 'dev',
        // Caminho base da URL. Deixe '' : o sistema descobre sozinho a pasta
        // do projeto no htdocs (ex.: /TCC-Projeto-Sistema-Web), com qualquer
        // nome. Só preencha se o servidor for configurado de um jeito diferente.
        'base_url'  => getenv('PAWSAFE_BASE_URL') ?: '',
        // Endereço público do sistema, usado nos links enviados por e-mail
        // (ex.: https://pawsafe.suaong.org.br ou http://localhost/TCC-Projeto-Sistema-Web).
        // Em 'dev', se ficar vazio, é descoberto pelo endereço aberto no navegador.
        // Em 'prod' é OBRIGATÓRIO: sem ele, o link de redefinição de senha não é enviado.
        'url'       => getenv('PAWSAFE_URL') ?: '',
        'fuso'      => 'America/Sao_Paulo',
    ],

    // Conexão com o MySQL do XAMPP.
    'banco' => [
        'host'   => getenv('PAWSAFE_DB_HOST') ?: '127.0.0.1',
        'porta'  => getenv('PAWSAFE_DB_PORT') ?: '3306',
        'nome'   => getenv('PAWSAFE_DB_NAME') ?: 'pawsafe',
        'usuario'=> getenv('PAWSAFE_DB_USER') ?: 'root',
        'senha'  => getenv('PAWSAFE_DB_PASS') ?: '',
        'charset'=> 'utf8mb4',
    ],

    // Sessão (login).
    'sessao' => [
        'nome'          => 'pawsafe_sessao',
        // Minutos de inatividade até expirar o login.
        'tempo_minutos' => 120,
    ],

    // Envio de e-mail (link de "Esqueci minha senha" e avisos de senha alterada).
    // Usa SMTP direto, sem biblioteca. Exemplo com Gmail: host smtp.gmail.com,
    // porta 587, seguranca 'tls', usuario = o endereço Gmail e senha = uma
    // "senha de app" (Conta Google → Segurança → Verificação em duas etapas →
    // Senhas de app). NÃO coloque a senha aqui: crie config/config.local.php
    // (fora do Git) a partir de config/config.local.exemplo.php.
    // Sem host (padrão), nada é enviado: em 'dev' a mensagem é gravada em
    // storage/emails/ para teste; em 'prod' o erro vai para o log.
    'email' => [
        'host'       => getenv('PAWSAFE_SMTP_HOST') ?: '',
        'porta'      => (int) (getenv('PAWSAFE_SMTP_PORT') ?: 587),
        'seguranca'  => getenv('PAWSAFE_SMTP_SECURE') ?: 'tls', // 'tls' (porta 587), 'ssl' (465) ou 'nenhuma'
        'usuario'    => getenv('PAWSAFE_SMTP_USER') ?: '',
        'senha'      => getenv('PAWSAFE_SMTP_PASS') ?: '',
        'remetente'  => getenv('PAWSAFE_MAIL_FROM') ?: '',      // vazio = usa o "usuario"
        'nome'       => 'PAWSAFE',
        'timeout'    => 15,
    ],

    // Redefinição de senha pelo e-mail.
    'senha' => [
        'link_minutos'    => 60, // validade do link
        'pedidos_por_hora'=> 3,  // links por conta a cada hora
    ],

    // Uploads (fotos de animais, documentos).
    'uploads' => [
        'pasta'        => dirname(__DIR__) . '/storage/uploads',
        'max_bytes'    => 4 * 1024 * 1024, // 4 MB por arquivo
        'tipos'        => ['image/jpeg', 'image/png', 'image/webp'], // fotos de animais
        // Documentos de adotantes: imagens ou PDF, até 5 MB cada, até 5 por adotante.
        'documentos'   => [
            'tipos'     => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
            'max_bytes' => 5 * 1024 * 1024,
            'max_por_adotante' => 5,
        ],
    ],
];
