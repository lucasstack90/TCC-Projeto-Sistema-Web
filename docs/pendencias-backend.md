# Pendências para o back-end (PHP MVC + MySQL)

Decisões e cuidados levantados durante o desenvolvimento do front-end que **precisam** ser
resolvidos quando o back-end for implementado. Marque cada item ao concluir.

> **Status (base já implementada):** o back-end em PHP puro com MVC já existe
> (ver `docs/padrao-do-projeto.md`). Já estão prontos: a base (autoloader,
> roteador, PDO, sessão), o **login com perfis** (senha em bcrypt), a
> **proteção CSRF** nas gravações, a classe de **validação no servidor**
> (`Core\Validator`) e o módulo de **Animais** como referência. Os itens abaixo
> que dependem de módulos ainda não integrados seguem pendentes. Onde o texto
> cita "Laravel" como ferramenta (ex.: `throttle`, Form Request), use o
> equivalente em PHP puro descrito no padrão do projeto.

## 1. Formulário público de voluntários (`voluntario-cadastro.html`)

É a única página do sistema aberta sem login, por isso é o ponto mais exposto a abuso
(alguém enviando inscrições falsas em massa).

- [ ] **Limite de envios por IP** com o middleware `throttle` do Laravel na rota pública
      (ex.: 5 envios por minuto; ajustar conforme o uso real).
- [ ] **CAPTCHA** no formulário (ex.: Cloudflare Turnstile, gratuito), validado no servidor.
- [ ] **Campo-armadilha (honeypot)**: campo invisível para pessoas; se vier preenchido,
      descartar a inscrição em silêncio.
- [ ] **Validação no servidor** (Form Request): e-mail válido e `unique` na tabela de
      voluntários, telefone com DDD, tamanho máximo de todos os campos, habilidades/dias/turnos
      só da lista permitida, consentimento LGPD obrigatório.
- [ ] **Confirmação por e-mail** (opcional, desejável): a inscrição só aparece em
      "Interessados" depois que a pessoa clicar no link recebido.
- [ ] **Proteção contra queda do servidor (DoS/DDoS)**: tratada na hospedagem
      (ex.: proxy como o Cloudflare na frente do site), não no formulário.

> Hoje (protótipo) nada disso existe: as validações estão só no JavaScript, que pode ser
> contornado pelo console do navegador, e a inscrição grava no `localStorage` de quem preenche.

## 2. Regras que hoje estão só no JavaScript

Precisam ser repetidas no servidor, senão qualquer pessoa contorna pelo console:

- [x] Adotantes: CPF válido e único, maior de 18 anos, consentimento LGPD (AdotanteController).
- [ ] Adoções: só abre processo para animal Disponível ou Em Lar Temporário; aprovar exige
      entrevista, visita e documentos; concluir exige o termo; concluir muda o animal para
      "Adotado" e cancela os outros processos do mesmo animal (fazer numa transação).
- [ ] Resgates: "Sem sucesso" e "Reabrir" exigem observação.
- [ ] Voluntários: quem é responsável por resgate não pode ser excluído, só inativado.

## 3. Modelo de dados

- [ ] Resgate guarda o **id** do voluntário responsável (chave estrangeira), não o nome.
      Remove o remendo atual que renomeia os resgates quando o voluntário muda de nome.
- [ ] Animal ↔ resgate de origem também por chave estrangeira.
- [x] Fotos de animais (storage/uploads/animais) e documentos de adotantes (storage/uploads/adotantes) em armazenamento de arquivos
      (`storage`), não em base64 dentro do banco.
- [ ] Valores em dinheiro em colunas `DECIMAL(10,2)`, nunca `FLOAT` (o JavaScript do protótipo
      usa números decimais comuns, que podem gerar erros de centavos em somas grandes).
- [ ] **Saldo calculado, não guardado:** o saldo vem de `SUM` das doações financeiras menos `SUM`
      das despesas (mais o saldo inicial), numa consulta ou *view* do MySQL. Não criar uma coluna
      `saldo` atualizada pelo PHP: se uma gravação falhar no meio, o saldo fica errado para sempre.
      Se um dia for preciso guardar (por desempenho), atualizar na **mesma transação** da despesa.
- [ ] Tabelas novas: `orcamentos` (categoria, valor mensal) e `configuracoes_financeiras`
      (saldo inicial e data). Despesa ganha `animal_id` (chave estrangeira opcional para `animais`).
- [ ] Regras do protótipo a repetir no servidor: valor maior que zero, data não futura, categoria da
      lista; aviso de saldo negativo e de orçamento estourado devolvidos pela API.
- [ ] Exportação da prestação de contas gerada no servidor (CSV/PDF), base do módulo de Relatório técnico.
- [ ] Doação **material** deve gerar uma entrada no Estoque (mesmo item, quantidade e unidade),
      para não ser registrada duas vezes à mão.
- [ ] Doações e despesas não devem ser apagadas de verdade: guardar quem alterou e quando
      (prestação de contas), em vez do "Excluir" do protótipo.

## 4. Acesso e LGPD

- [x] Login real com senha criptografada (bcrypt) e sessão; todas as páginas internas
      exigem usuário autenticado.
- [x] Dados pessoais (CPF, documentos, contatos) visíveis só para os perfis com permissão.
- [x] Limite de tentativas de login: 5 senhas erradas em 15 minutos bloqueiam aquele
      e-mail naquele IP por 15 minutos (`Models\TentativaLogin`, tabela `tentativas_login`).
- [x] Cookie de sessão com `secure` automático quando o site é aberto por HTTPS.
- [x] "Esqueci minha senha" por e-mail (link de uso único, 1 hora) e troca da
      própria senha; trocar a senha encerra as outras sessões.
- [x] Nada fica no navegador: todos os módulos gravam no MySQL (sem `localStorage`).
- [x] Política de privacidade pública (`Pages/privacidade.html`) com finalidade, base
      legal, prazos de guarda e contato do encarregado; aviso no formulário público.
- [x] Direitos do titular: exportar (JSON), corrigir (formulário) e anonimizar
      adotantes e voluntários, com registro de cada pedido (`lgpd_solicitacoes`).
- [ ] Prazos de guarda: hoje a anonimização é feita pela coordenação, caso a caso.
      Falta um aviso (ou rotina) que liste os cadastros que passaram do prazo.
- [ ] Contribuintes (doadores/fornecedores): ainda sem exportar/anonimizar pela tela.
- [x] Gravações em mais de uma tabela (animal + pesagem + foto, registro clínico +
      ficha) feitas numa transação (`Database::transacao`): grava tudo ou nada.
