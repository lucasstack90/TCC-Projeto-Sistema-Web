-- =====================================================================
-- PAWSAFE — Criação do banco (MySQL / MariaDB do XAMPP)
-- =====================================================================
-- Como usar:
--   1. Abra o phpMyAdmin (http://localhost/phpmyadmin) com o MySQL ligado.
--   2. Importe este arquivo, OU cole o conteúdo na aba SQL e execute.
--   Ele cria o banco "pawsafe", as tabelas da base (usuários) e do módulo de
--   Animais, e cadastra usuários de cada perfil (administrador, financeiro, equipe,
--   veterinário, voluntário) para o primeiro acesso. Pode ser importado de novo sem
--   duplicar dados — e atualiza bancos criados em versões anteriores.
--
-- Decisões alinhadas a docs/pendencias-backend.md:
--   - Valores monetários (nos módulos financeiros) usarão DECIMAL, nunca FLOAT.
--   - Fotos ficam no sistema de arquivos (storage/), não em base64 no banco:
--     a coluna "foto" guarda só o caminho/nome do arquivo (ou uma URL externa).
--   - Datas de criação/alteração em todas as tabelas, para auditoria e LGPD.
-- =====================================================================

-- Garante que os acentos (ex.: 'Cão', 'Fêmea') sejam lidos como UTF-8, seja
-- importando pelo phpMyAdmin ou pelo terminal do MySQL.
SET NAMES utf8mb4;

CREATE DATABASE IF NOT EXISTS pawsafe
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE pawsafe;

-- ---------------------------------------------------------------------
-- Usuários do sistema (equipe da ONG)
-- ---------------------------------------------------------------------
-- LGPD: guarda o mínimo (nome, e-mail) e NUNCA a senha em texto puro —
-- apenas o hash bcrypt gerado por password_hash() no PHP.
CREATE TABLE IF NOT EXISTS usuarios (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nome         VARCHAR(120)  NOT NULL,
    email        VARCHAR(150)  NOT NULL,
    senha_hash   VARCHAR(255)  NOT NULL,
    -- Perfis e o que cada um pode fazer: app/Core/Permissoes.php
    perfil       ENUM('administrador', 'financeiro', 'equipe', 'veterinario', 'voluntario') NOT NULL DEFAULT 'voluntario',
    ativo        TINYINT(1)    NOT NULL DEFAULT 1,
    -- Aumenta a cada troca de senha: sessões abertas com a senha antiga caem.
    senha_versao INT UNSIGNED  NOT NULL DEFAULT 0,
    criado_em    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_usuarios_email (email)
) ENGINE=InnoDB;

-- Atualização de bancos criados em versões anteriores:
--   'admin' e 'funcionario' -> 'administrador' (ninguém perde acesso).
-- Em banco novo estes comandos não mudam nada; pode rodar sempre.
ALTER TABLE usuarios MODIFY perfil
    ENUM('admin', 'funcionario', 'administrador', 'financeiro', 'equipe', 'veterinario', 'voluntario') NOT NULL DEFAULT 'voluntario';
UPDATE usuarios SET perfil = 'administrador' WHERE perfil IN ('admin', 'funcionario');
ALTER TABLE usuarios MODIFY perfil
    ENUM('administrador', 'financeiro', 'equipe', 'veterinario', 'voluntario') NOT NULL DEFAULT 'voluntario';

-- ---------------------------------------------------------------------
-- Animais abrigados
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS animais (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nome          VARCHAR(80)  NOT NULL,
    especie       ENUM('Cão', 'Gato', 'Outros') NOT NULL,
    raca          VARCHAR(80)  NULL,
    cor           VARCHAR(60)  NULL,
    idade         VARCHAR(40)  NULL,
    data_chegada  DATE         NULL,
    sexo          ENUM('Macho', 'Fêmea', 'Não identificado') NULL,
    porte         ENUM('Pequeno', 'Médio', 'Grande') NULL,
    status        ENUM('Disponível', 'Adotado', 'Em Tratamento', 'Resgatado', 'Em Lar Temporário')
                  NOT NULL DEFAULT 'Disponível',
    foto          VARCHAR(255) NULL,              -- caminho em storage/ ou URL
    peso          DECIMAL(6,2) NULL,              -- kg
    vacinado      TINYINT(1)   NOT NULL DEFAULT 0,
    castrado      TINYINT(1)   NOT NULL DEFAULT 0,
    microchip     TINYINT(1)   NOT NULL DEFAULT 0,
    observacoes   TEXT         NULL,
    -- Exclusão lógica: o animal some das listas, mas a ficha clínica, as adoções
    -- e as despesas ligadas a ele continuam guardadas (prestação de contas).
    excluido_em   DATETIME     NULL,
    excluido_por  INT UNSIGNED NULL,
    -- origem_resgate_id virá quando o módulo de Resgates existir:
    -- origem_resgate_id INT UNSIGNED NULL, FOREIGN KEY -> resgates(id)
    criado_em     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_animais_status (status),
    KEY idx_animais_especie (especie)
) ENGINE=InnoDB;

-- Registros clínicos da ficha do animal (vacinas, histórico, pesagens)
-- ---------------------------------------------------------------------
-- Auditoria em todos: quem registrou (registrado_por), quem corrigiu por último
-- (atualizado_por) e quem removeu (removido_por). Registro removido não é
-- apagado: some da ficha, mas fica guardado. As chaves estrangeiras para
-- usuarios e veterinarios são criadas mais abaixo, depois dessas tabelas.

-- Vacinas aplicadas a um animal
CREATE TABLE IF NOT EXISTS vacinas (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    animal_id      INT UNSIGNED NOT NULL,
    nome           VARCHAR(80)  NOT NULL,
    data           DATE         NULL,
    proxima        DATE         NULL,
    lote           VARCHAR(60)  NULL,
    veterinario    VARCHAR(120) NULL,                -- nome (também de quem não é cadastrado)
    veterinario_id INT UNSIGNED NULL,                -- veterinário cadastrado, quando houver
    registrado_por INT UNSIGNED NULL,
    criado_em      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_por INT UNSIGNED NULL,
    atualizado_em  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    removido_em    DATETIME     NULL,
    removido_por   INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_vacinas_animal (animal_id)
) ENGINE=InnoDB;

-- Atendimentos / histórico clínico
CREATE TABLE IF NOT EXISTS atendimentos (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    animal_id      INT UNSIGNED NOT NULL,
    tipo           VARCHAR(40)  NULL,
    data           DATE         NULL,
    descricao      VARCHAR(255) NULL,
    veterinario    VARCHAR(120) NULL,
    veterinario_id INT UNSIGNED NULL,
    observacoes    TEXT         NULL,
    registrado_por INT UNSIGNED NULL,
    criado_em      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_por INT UNSIGNED NULL,
    atualizado_em  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    removido_em    DATETIME     NULL,
    removido_por   INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_atendimentos_animal (animal_id)
) ENGINE=InnoDB;

-- Pesagens (o peso atual do animal é sempre a pesagem mais recente)
CREATE TABLE IF NOT EXISTS pesagens (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    animal_id      INT UNSIGNED NOT NULL,
    peso           DECIMAL(6,2) NOT NULL,
    data           DATE         NULL,
    nota           VARCHAR(120) NULL,
    registrado_por INT UNSIGNED NULL,
    criado_em      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_por INT UNSIGNED NULL,
    atualizado_em  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    removido_em    DATETIME     NULL,
    removido_por   INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_pesagens_animal (animal_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Veterinários (módulo de Animais)
-- ---------------------------------------------------------------------
-- Cadastro dos profissionais que aplicam vacinas, fazem procedimentos e
-- assinam o relatório técnico. Evita digitar o nome a cada vacina.
CREATE TABLE IF NOT EXISTS veterinarios (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nome          VARCHAR(120) NOT NULL,
    crmv          VARCHAR(20)  NOT NULL,                 -- só números
    crmv_uf       CHAR(2)      NOT NULL DEFAULT 'PR',
    vinculo       VARCHAR(40)  NULL,                     -- Clínica parceira, Voluntário(a)...
    especialidade VARCHAR(80)  NULL,
    clinica       VARCHAR(120) NULL,
    telefone      VARCHAR(20)  NULL,
    email         VARCHAR(150) NULL,
    observacoes   TEXT         NULL,
    ativo         TINYINT(1)   NOT NULL DEFAULT 1,
    criado_em     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_vet_crmv (crmv, crmv_uf)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Contribuintes (módulo Financeiro): doadores frequentes e fornecedores
-- ---------------------------------------------------------------------
-- LGPD: guarda dado pessoal (CPF, endereço, contato) de pessoa física, por isso
-- registra o consentimento e a data. Pessoa jurídica usa CNPJ (dado da empresa).
-- O documento é guardado só com dígitos; a interface formata ao exibir.
CREATE TABLE IF NOT EXISTS contribuintes (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tipo           ENUM('Pessoa física', 'Pessoa jurídica') NOT NULL,
    nome           VARCHAR(120) NOT NULL,                -- nome ou razão social
    documento      VARCHAR(14)  NOT NULL,                -- CPF (11) ou CNPJ (14), só dígitos
    nome_fantasia  VARCHAR(120) NULL,
    contato        VARCHAR(120) NULL,                    -- pessoa de contato (PJ)
    telefone       VARCHAR(20)  NULL,
    email          VARCHAR(150) NULL,
    cep            VARCHAR(9)   NULL,
    logradouro     VARCHAR(150) NULL,
    numero         VARCHAR(20)  NULL,
    complemento    VARCHAR(80)  NULL,
    bairro         VARCHAR(80)  NULL,
    cidade         VARCHAR(80)  NULL,
    uf             CHAR(2)      NULL,
    doador         TINYINT(1)   NOT NULL DEFAULT 1,
    fornecedor     TINYINT(1)   NOT NULL DEFAULT 0,
    observacoes    TEXT         NULL,
    consentimento  TINYINT(1)   NULL,                    -- LGPD (pessoa física)
    consentimento_em TIMESTAMP  NULL,
    ativo          TINYINT(1)   NOT NULL DEFAULT 1,
    criado_em      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_contrib_documento (documento),
    KEY idx_contrib_papel (doador, fornecedor)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Adotantes (módulo de Adoções) — dados pessoais (LGPD)
-- ---------------------------------------------------------------------
-- Só administrador e equipe acessam (permissão adotantes.gerenciar). Excluir é
-- lógico: o cadastro some da lista, mas fica no histórico das adoções.
CREATE TABLE IF NOT EXISTS adotantes (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nome             VARCHAR(120) NOT NULL,
    cpf              CHAR(11)     NULL,               -- só os dígitos (NULL depois de anonimizado)
    nascimento       DATE         NULL,
    telefone         VARCHAR(20)  NULL,
    email            VARCHAR(160) NULL,
    rua              VARCHAR(120) NULL,
    numero           VARCHAR(10)  NULL,
    bairro           VARCHAR(80)  NULL,
    cidade           VARCHAR(80)  NULL,
    tipo_moradia     VARCHAR(20)  NULL,
    propriedade      VARCHAR(20)  NULL,
    tem_quintal      TINYINT(1)   NOT NULL DEFAULT 0,
    tem_telas        TINYINT(1)   NOT NULL DEFAULT 0,
    moradores        TINYINT UNSIGNED NULL,
    tem_criancas     TINYINT(1)   NOT NULL DEFAULT 0,
    outros_animais   VARCHAR(200) NULL,
    horas_sozinho    TINYINT UNSIGNED NULL,
    experiencia      VARCHAR(500) NULL,
    motivacao        VARCHAR(500) NULL,
    consentimento    TINYINT(1)   NOT NULL DEFAULT 0, -- autorização LGPD
    consentimento_em DATETIME     NULL,
    criado_em        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    criado_por       INT UNSIGNED NULL,
    atualizado_em    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por   INT UNSIGNED NULL,
    excluido_em      DATETIME     NULL,
    excluido_por     INT UNSIGNED NULL,
    anonimizado_em   DATETIME     NULL,               -- LGPD: dados pessoais apagados, fica só o histórico
    anonimizado_por  INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_adotantes_cpf (cpf),
    CONSTRAINT fk_adotantes_criado     FOREIGN KEY (criado_por)     REFERENCES usuarios (id) ON DELETE SET NULL,
    CONSTRAINT fk_adotantes_atualizado FOREIGN KEY (atualizado_por) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Documentos anexados ao adotante (RG, CPF, comprovante de residência...).
-- O arquivo fica em storage/uploads/adotantes/ (fora da pasta pública) e só é
-- entregue pela API a quem tem acesso aos adotantes. Remover não apaga: guarda
-- quem removeu e quando.
CREATE TABLE IF NOT EXISTS documentos_adotante (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    adotante_id   INT UNSIGNED NOT NULL,
    nome_original VARCHAR(160) NOT NULL,
    arquivo       VARCHAR(80)  NOT NULL,              -- nome no disco (aleatório)
    tipo          VARCHAR(60)  NOT NULL,              -- tipo conferido pelo conteúdo (image/jpeg, application/pdf...)
    tamanho       INT UNSIGNED NOT NULL,
    enviado_por   INT UNSIGNED NULL,
    criado_em     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    removido_em   DATETIME     NULL,
    removido_por  INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_documentos_adotante (adotante_id),
    CONSTRAINT fk_documentos_adotante FOREIGN KEY (adotante_id) REFERENCES adotantes (id) ON DELETE RESTRICT,
    CONSTRAINT fk_documentos_enviado  FOREIGN KEY (enviado_por) REFERENCES usuarios (id)  ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Tentativas de login (proteção contra adivinhação de senha)
-- ---------------------------------------------------------------------
-- Conta as senhas erradas por IP + e-mail (Models\TentativaLogin). A chave é
-- um hash: a tabela não guarda o e-mail nem o IP em texto (LGPD). O login
-- certo apaga a linha; linhas antigas são limpas sozinhas.
CREATE TABLE IF NOT EXISTS tentativas_login (
    chave      CHAR(64)          NOT NULL,              -- sha256 de IP + e-mail
    erros      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    inicio     DATETIME          NOT NULL,              -- primeiro erro da janela atual
    PRIMARY KEY (chave),
    KEY idx_tentativas_inicio (inicio)
) ENGINE=InnoDB;

-- "Esqueci minha senha": cada link enviado por e-mail. Guarda só o hash
-- (sha256) do código do link, nunca o código: quem ler o banco não consegue
-- usar o link. Vale uma vez e por pouco tempo (config.php, "senha").
CREATE TABLE IF NOT EXISTS senha_redefinicoes (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    usuario_id  INT UNSIGNED NOT NULL,
    token_hash  CHAR(64)     NOT NULL,
    expira_em   DATETIME     NOT NULL,
    usado_em    DATETIME     NULL,
    criado_em   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_senha_token (token_hash),
    KEY idx_senha_usuario (usuario_id, criado_em),
    CONSTRAINT fk_senha_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- Módulos que antes ficavam no navegador (localStorage) e agora ficam aqui:
-- voluntários, resgates, processos de adoção, financeiro, estoque e relatório.
-- O navegador não guarda mais nenhum dado: tudo passa pela API (PHP) e o
-- servidor confere as regras e as permissões de cada perfil.
-- =====================================================================

-- ---------------------------------------------------------------------
-- Voluntários e equipe
-- ---------------------------------------------------------------------
-- LGPD: dados de contato de pessoas físicas. Quem se inscreve pelo formulário
-- público entra como "Interessado" e dá o consentimento no próprio formulário.
CREATE TABLE IF NOT EXISTS voluntarios (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nome             VARCHAR(120) NOT NULL,
    email            VARCHAR(160) NOT NULL,
    telefone         VARCHAR(20)  NOT NULL,
    funcao           ENUM('Voluntário', 'Coordenação', 'Veterinário(a)', 'Administração') NOT NULL DEFAULT 'Voluntário',
    status           ENUM('Interessado', 'Ativo', 'Inativo') NOT NULL DEFAULT 'Interessado',
    habilidades      SET('Resgate', 'Cuidados e limpeza', 'Cuidados veterinários', 'Transporte', 'Lar temporário', 'Eventos e feiras', 'Redes sociais', 'Arrecadação') NOT NULL,
    experiencia      VARCHAR(1000) NULL,
    dias             SET('Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom') NOT NULL,
    turnos           SET('Manhã', 'Tarde', 'Noite') NOT NULL,
    observacoes      VARCHAR(1000) NULL,
    origem           ENUM('Formulário', 'Cadastro interno') NOT NULL DEFAULT 'Formulário',
    consentimento    TINYINT(1)   NOT NULL DEFAULT 0,
    consentimento_em DATETIME     NULL,
    data_cadastro    DATE         NOT NULL,
    criado_em        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    criado_por       INT UNSIGNED NULL,            -- NULL = veio do formulário público
    atualizado_em    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por   INT UNSIGNED NULL,
    anonimizado_em   DATETIME     NULL,            -- LGPD: dados pessoais apagados, fica só o histórico
    anonimizado_por  INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_voluntarios_email (email),
    KEY idx_voluntarios_status (status),
    CONSTRAINT fk_voluntarios_criado     FOREIGN KEY (criado_por)     REFERENCES usuarios (id) ON DELETE SET NULL,
    CONSTRAINT fk_voluntarios_atualizado FOREIGN KEY (atualizado_por) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Resgates (ocorrências)
-- ---------------------------------------------------------------------
-- O responsável é um voluntário da equipe (chave estrangeira): renomear o
-- voluntário não quebra o histórico, e quem tem resgate não pode ser excluído.
CREATE TABLE IF NOT EXISTS resgates (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    data            DATE         NOT NULL,          -- data do ocorrido
    rua             VARCHAR(120) NOT NULL,
    numero          VARCHAR(10)  NULL,
    bairro          VARCHAR(80)  NOT NULL,
    cidade          VARCHAR(80)  NOT NULL,
    referencia      VARCHAR(200) NULL,
    especie         ENUM('Cão', 'Gato', 'Outros') NOT NULL,
    quantidade      SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    prioridade      ENUM('Baixa', 'Média', 'Alta', 'Crítica') NOT NULL DEFAULT 'Média',
    descricao       VARCHAR(1000) NOT NULL,
    responsavel_id  INT UNSIGNED NOT NULL,
    informante      VARCHAR(120) NULL,              -- quem avisou (texto livre)
    etapa           ENUM('Pendente', 'Em atendimento', 'Concluído', 'Sem sucesso') NOT NULL DEFAULT 'Pendente',
    encerrado_em    DATE         NULL,
    criado_em       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    criado_por      INT UNSIGNED NULL,
    atualizado_em   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_resgates_etapa (etapa),
    CONSTRAINT fk_resgates_responsavel FOREIGN KEY (responsavel_id) REFERENCES voluntarios (id) ON DELETE RESTRICT,
    CONSTRAINT fk_resgates_criado      FOREIGN KEY (criado_por)     REFERENCES usuarios (id)    ON DELETE SET NULL
) ENGINE=InnoDB;

-- Animais cadastrados a partir de cada resgate.
CREATE TABLE IF NOT EXISTS resgate_animais (
    resgate_id INT UNSIGNED NOT NULL,
    animal_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (resgate_id, animal_id),
    UNIQUE KEY uq_resgate_animais_animal (animal_id),   -- um animal vem de um resgate só
    CONSTRAINT fk_resgate_animais_resgate FOREIGN KEY (resgate_id) REFERENCES resgates (id) ON DELETE RESTRICT,
    CONSTRAINT fk_resgate_animais_animal  FOREIGN KEY (animal_id)  REFERENCES animais (id)  ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Linha do tempo da ocorrência (mudanças de etapa e observações).
CREATE TABLE IF NOT EXISTS resgate_historico (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    resgate_id  INT UNSIGNED NOT NULL,
    data        DATE         NOT NULL,
    etapa       ENUM('Pendente', 'Em atendimento', 'Concluído', 'Sem sucesso') NOT NULL,
    texto       VARCHAR(500) NOT NULL,
    usuario_id  INT UNSIGNED NULL,
    criado_em   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_resgate_historico_resgate (resgate_id),
    CONSTRAINT fk_resgate_historico_resgate FOREIGN KEY (resgate_id) REFERENCES resgates (id) ON DELETE CASCADE,
    CONSTRAINT fk_resgate_historico_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Processos de adoção
-- ---------------------------------------------------------------------
-- Novo → Em análise → Aprovada → Concluída (ou Recusada / Cancelada).
-- A verificação (entrevista, visita, documentos, termo) fica em colunas próprias.
CREATE TABLE IF NOT EXISTS adocoes (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    animal_id      INT UNSIGNED NOT NULL,
    adotante_id    INT UNSIGNED NOT NULL,
    etapa          ENUM('Novo', 'Em análise', 'Aprovada', 'Concluída', 'Recusada', 'Cancelada') NOT NULL DEFAULT 'Novo',
    aberto_em      DATE         NOT NULL,
    encerrado_em   DATE         NULL,
    entrevista     TINYINT(1)   NOT NULL DEFAULT 0,
    visita         TINYINT(1)   NOT NULL DEFAULT 0,
    documentos     TINYINT(1)   NOT NULL DEFAULT 0,
    termo          TINYINT(1)   NOT NULL DEFAULT 0,
    criado_em      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    criado_por     INT UNSIGNED NULL,
    atualizado_em  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_adocoes_etapa (etapa),
    CONSTRAINT fk_adocoes_animal   FOREIGN KEY (animal_id)   REFERENCES animais (id)   ON DELETE RESTRICT,
    CONSTRAINT fk_adocoes_adotante FOREIGN KEY (adotante_id) REFERENCES adotantes (id) ON DELETE RESTRICT,
    CONSTRAINT fk_adocoes_criado   FOREIGN KEY (criado_por)  REFERENCES usuarios (id)  ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS adocao_historico (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    adocao_id   INT UNSIGNED NOT NULL,
    data        DATE         NOT NULL,
    etapa       ENUM('Novo', 'Em análise', 'Aprovada', 'Concluída', 'Recusada', 'Cancelada') NOT NULL,
    texto       VARCHAR(500) NOT NULL,
    usuario_id  INT UNSIGNED NULL,
    criado_em   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_adocao_historico_adocao (adocao_id),
    CONSTRAINT fk_adocao_historico_adocao  FOREIGN KEY (adocao_id)  REFERENCES adocoes (id)  ON DELETE CASCADE,
    CONSTRAINT fk_adocao_historico_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Financeiro: doações, despesas, orçamento e saldo inicial
-- ---------------------------------------------------------------------
-- Valores em DECIMAL (nunca FLOAT). O saldo não é guardado: é calculado
-- (saldo inicial + doações em dinheiro − despesas).
CREATE TABLE IF NOT EXISTS doacoes (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    data            DATE          NOT NULL,
    origem          ENUM('Pessoa física', 'Pessoa jurídica') NOT NULL,
    doador          VARCHAR(150)  NULL,              -- vazio = doador não identificado
    contribuinte_id INT UNSIGNED  NULL,
    tipo            ENUM('Financeira', 'Material') NOT NULL,
    valor           DECIMAL(10,2) NULL,              -- só doação financeira
    forma_pagamento ENUM('PIX', 'Dinheiro', 'Transferência', 'Cartão', 'Boleto') NULL,
    item            VARCHAR(150)  NULL,              -- só doação material
    quantidade      DECIMAL(12,3) NULL,
    unidade         ENUM('kg', 'un', 'L', 'mL') NULL,
    observacoes     VARCHAR(500)  NULL,
    criado_em       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    criado_por      INT UNSIGNED  NULL,
    atualizado_em   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por  INT UNSIGNED  NULL,
    PRIMARY KEY (id),
    KEY idx_doacoes_data (data),
    CONSTRAINT fk_doacoes_contribuinte FOREIGN KEY (contribuinte_id) REFERENCES contribuintes (id) ON DELETE SET NULL,
    CONSTRAINT fk_doacoes_criado       FOREIGN KEY (criado_por)      REFERENCES usuarios (id)      ON DELETE SET NULL,
    CONSTRAINT fk_doacoes_atualizado   FOREIGN KEY (atualizado_por)  REFERENCES usuarios (id)      ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS despesas (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    data            DATE          NOT NULL,
    categoria       ENUM('Veterinário', 'Medicamentos', 'Ração e alimentação', 'Higiene e limpeza', 'Transporte', 'Manutenção', 'Outros') NOT NULL,
    descricao       VARCHAR(200)  NOT NULL,
    valor           DECIMAL(10,2) NOT NULL,
    pago_a          VARCHAR(150)  NULL,
    contribuinte_id INT UNSIGNED  NULL,              -- fornecedor cadastrado
    animal_id       INT UNSIGNED  NULL,              -- despesa de um animal (custo por animal)
    observacoes     VARCHAR(500)  NULL,
    criado_em       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    criado_por      INT UNSIGNED  NULL,
    atualizado_em   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por  INT UNSIGNED  NULL,
    PRIMARY KEY (id),
    KEY idx_despesas_data (data),
    CONSTRAINT fk_despesas_contribuinte FOREIGN KEY (contribuinte_id) REFERENCES contribuintes (id) ON DELETE SET NULL,
    CONSTRAINT fk_despesas_animal       FOREIGN KEY (animal_id)       REFERENCES animais (id)       ON DELETE SET NULL,
    CONSTRAINT fk_despesas_criado       FOREIGN KEY (criado_por)      REFERENCES usuarios (id)      ON DELETE SET NULL,
    CONSTRAINT fk_despesas_atualizado   FOREIGN KEY (atualizado_por)  REFERENCES usuarios (id)      ON DELETE SET NULL
) ENGINE=InnoDB;

-- Orçamento mensal por categoria de despesa.
CREATE TABLE IF NOT EXISTS orcamentos (
    categoria      ENUM('Veterinário', 'Medicamentos', 'Ração e alimentação', 'Higiene e limpeza', 'Transporte', 'Manutenção', 'Outros') NOT NULL,
    valor          DECIMAL(10,2) NOT NULL DEFAULT 0,
    atualizado_em  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por INT UNSIGNED  NULL,
    PRIMARY KEY (categoria),
    CONSTRAINT fk_orcamentos_atualizado FOREIGN KEY (atualizado_por) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Saldo inicial: dinheiro em caixa quando a organização começou a usar o sistema (linha única, id = 1).
CREATE TABLE IF NOT EXISTS saldo_inicial (
    id             TINYINT UNSIGNED NOT NULL DEFAULT 1,
    valor          DECIMAL(10,2) NOT NULL DEFAULT 0,
    data           DATE          NULL,
    atualizado_em  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por INT UNSIGNED  NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_saldo_inicial_atualizado FOREIGN KEY (atualizado_por) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Estoque
-- ---------------------------------------------------------------------
-- O saldo NUNCA é digitado: é a soma das movimentações (entradas − saídas).
-- Lançamento errado não é apagado: recebe um estorno (estorno_de / estornado_por).
CREATE TABLE IF NOT EXISTS estoque_itens (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nome              VARCHAR(120) NOT NULL,
    categoria         ENUM('Ração', 'Medicamento', 'Vacina', 'Higiene e limpeza', 'Utensílio') NOT NULL,
    unidade           ENUM('kg', 'g', 'L', 'mL', 'un') NOT NULL,
    minimo            DECIMAL(12,3) NOT NULL DEFAULT 0,
    controla_validade TINYINT(1)    NOT NULL DEFAULT 0,  -- lotes com validade (saída FEFO)
    observacoes       VARCHAR(500)  NULL,
    ativo             TINYINT(1)    NOT NULL DEFAULT 1,
    criado_em         TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em     TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_estoque_itens_nome (nome)
) ENGINE=InnoDB;

-- Embalagens do item (ex.: "Saco 15 kg" = 15 unidades do item).
CREATE TABLE IF NOT EXISTS estoque_embalagens (
    id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    item_id  INT UNSIGNED NOT NULL,
    nome     VARCHAR(60)  NOT NULL,
    tamanho  DECIMAL(12,3) NOT NULL,
    ordem    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_estoque_embalagens_item (item_id),
    CONSTRAINT fk_estoque_embalagens_item FOREIGN KEY (item_id) REFERENCES estoque_itens (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS estoque_movimentacoes (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    item_id          INT UNSIGNED NOT NULL,
    tipo             ENUM('entrada', 'saida') NOT NULL,
    motivo           ENUM('doacao', 'compra', 'consumo', 'uso_animal', 'perda', 'repasse', 'ajuste', 'estorno') NOT NULL,
    quantidade       DECIMAL(12,3) NOT NULL,
    data             DATE          NOT NULL,
    embalagem_rotulo VARCHAR(80)   NULL,             -- ex.: "2 × Saco 15 kg"
    usuario_id       INT UNSIGNED  NULL,
    usuario_nome     VARCHAR(120)  NOT NULL,          -- nome de quem registrou, como estava no dia
    animal_id        INT UNSIGNED  NULL,              -- "uso em animal"
    parte            VARCHAR(150)  NULL,              -- doador, fornecedor ou ONG de destino
    observacao       VARCHAR(500)  NULL,
    estorno_de       INT UNSIGNED  NULL,
    estornado_por    INT UNSIGNED  NULL,
    criado_em        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_estoque_mov_item (item_id, data),
    CONSTRAINT fk_estoque_mov_item    FOREIGN KEY (item_id)    REFERENCES estoque_itens (id) ON DELETE RESTRICT,
    CONSTRAINT fk_estoque_mov_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id)      ON DELETE SET NULL,
    CONSTRAINT fk_estoque_mov_animal  FOREIGN KEY (animal_id)  REFERENCES animais (id)       ON DELETE SET NULL
) ENGINE=InnoDB;

-- Lotes de cada movimentação (itens com validade).
CREATE TABLE IF NOT EXISTS estoque_mov_lotes (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    movimentacao_id  INT UNSIGNED NOT NULL,
    lote             VARCHAR(40)   NOT NULL,
    validade         DATE          NOT NULL,
    quantidade       DECIMAL(12,3) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_estoque_lotes_mov (movimentacao_id),
    KEY idx_estoque_lotes_lote (lote),
    CONSTRAINT fk_estoque_lotes_mov FOREIGN KEY (movimentacao_id) REFERENCES estoque_movimentacoes (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Relatório técnico (prestação de contas)
-- ---------------------------------------------------------------------
-- Configuração única (id = 1): identificação da ONG, parceria e metas mensais.
CREATE TABLE IF NOT EXISTS relatorio_configuracao (
    id               TINYINT UNSIGNED NOT NULL DEFAULT 1,
    ong_nome         VARCHAR(150) NULL,
    ong_cnpj         VARCHAR(20)  NULL,
    ong_endereco     VARCHAR(200) NULL,
    ong_cidade       VARCHAR(80)  NULL,
    ong_telefone     VARCHAR(20)  NULL,
    ong_email        VARCHAR(160) NULL,
    representante    VARCHAR(120) NULL,
    representante_cargo VARCHAR(80) NULL,
    veterinario_nome VARCHAR(120) NULL,
    veterinario_registro VARCHAR(40) NULL,
    encarregado_nome VARCHAR(120) NULL,           -- encarregado de dados (LGPD, art. 41)
    encarregado_email VARCHAR(160) NULL,
    recurso_publico  TINYINT(1)   NOT NULL DEFAULT 0,
    instrumento      VARCHAR(200) NULL,
    concedente       VARCHAR(200) NULL,
    objeto           VARCHAR(1000) NULL,
    vigencia_inicio  DATE         NULL,
    vigencia_fim     DATE         NULL,
    meta_resgates    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    meta_adocoes     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    meta_vacinas     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    meta_atendimentos SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    atualizado_em    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por   INT UNSIGNED NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_relatorio_config_atualizado FOREIGN KEY (atualizado_por) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Análise escrita pela equipe, uma por período (ex.: "2026-01-01_2026-12-31").
CREATE TABLE IF NOT EXISTS relatorio_analises (
    periodo          VARCHAR(21)   NOT NULL,
    atividades       VARCHAR(2000) NULL,
    dificuldades     VARCHAR(2000) NULL,
    proximos_passos  VARCHAR(2000) NULL,
    atualizado_em    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por   INT UNSIGNED  NULL,
    PRIMARY KEY (periodo),
    CONSTRAINT fk_relatorio_analises_atualizado FOREIGN KEY (atualizado_por) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Registro dos pedidos dos titulares atendidos (LGPD, art. 18): quem pediu a
-- exportação ou a anonimização, de quem e quando. Não guarda dado pessoal:
-- só o tipo e o número do cadastro.
CREATE TABLE IF NOT EXISTS lgpd_solicitacoes (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    acao          ENUM('exportacao', 'anonimizacao') NOT NULL,
    titular_tipo  ENUM('adotante', 'voluntario') NOT NULL,
    titular_id    INT UNSIGNED NOT NULL,
    observacao    VARCHAR(300) NULL,
    usuario_id    INT UNSIGNED NULL,
    criado_em     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_lgpd_titular (titular_tipo, titular_id),
    CONSTRAINT fk_lgpd_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Atualização de bancos criados em versões anteriores (ficha do animal)
-- ---------------------------------------------------------------------
-- Pode rodar sempre: em banco novo não muda nada. Usa a sintaxe IF EXISTS /
-- IF NOT EXISTS do MariaDB (o banco do XAMPP).
-- Troca de senha derruba as sessões abertas com a senha antiga.
ALTER TABLE usuarios
    ADD COLUMN IF NOT EXISTS senha_versao INT UNSIGNED NOT NULL DEFAULT 0 AFTER ativo;

-- LGPD: anonimização de adotantes e voluntários e o encarregado de dados.
ALTER TABLE adotantes MODIFY cpf CHAR(11) NULL;
ALTER TABLE adotantes
    ADD COLUMN IF NOT EXISTS anonimizado_em  DATETIME     NULL AFTER excluido_por,
    ADD COLUMN IF NOT EXISTS anonimizado_por INT UNSIGNED NULL AFTER anonimizado_em;
ALTER TABLE voluntarios
    ADD COLUMN IF NOT EXISTS anonimizado_em  DATETIME     NULL AFTER atualizado_por,
    ADD COLUMN IF NOT EXISTS anonimizado_por INT UNSIGNED NULL AFTER anonimizado_em;
ALTER TABLE relatorio_configuracao
    ADD COLUMN IF NOT EXISTS encarregado_nome  VARCHAR(120) NULL AFTER veterinario_registro,
    ADD COLUMN IF NOT EXISTS encarregado_email VARCHAR(160) NULL AFTER encarregado_nome;

-- Tema da interface escolhido por cada usuário (NULL = segue o sistema operacional).
ALTER TABLE usuarios
    ADD COLUMN IF NOT EXISTS tema ENUM('claro', 'escuro') NULL AFTER ativo;

ALTER TABLE animais
    MODIFY sexo ENUM('Macho', 'Fêmea', 'Não identificado') NULL,
    ADD COLUMN IF NOT EXISTS excluido_em  DATETIME     NULL AFTER observacoes,
    ADD COLUMN IF NOT EXISTS excluido_por INT UNSIGNED NULL AFTER excluido_em;

ALTER TABLE vacinas
    ADD COLUMN IF NOT EXISTS veterinario_id INT UNSIGNED NULL AFTER veterinario,
    ADD COLUMN IF NOT EXISTS registrado_por INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS criado_em      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN IF NOT EXISTS atualizado_por INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS atualizado_em  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    ADD COLUMN IF NOT EXISTS removido_em    DATETIME NULL,
    ADD COLUMN IF NOT EXISTS removido_por   INT UNSIGNED NULL;
ALTER TABLE atendimentos
    ADD COLUMN IF NOT EXISTS veterinario_id INT UNSIGNED NULL AFTER veterinario,
    ADD COLUMN IF NOT EXISTS registrado_por INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS criado_em      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN IF NOT EXISTS atualizado_por INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS atualizado_em  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    ADD COLUMN IF NOT EXISTS removido_em    DATETIME NULL,
    ADD COLUMN IF NOT EXISTS removido_por   INT UNSIGNED NULL;
ALTER TABLE pesagens
    ADD COLUMN IF NOT EXISTS registrado_por INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS criado_em      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN IF NOT EXISTS atualizado_por INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS atualizado_em  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    ADD COLUMN IF NOT EXISTS removido_em    DATETIME NULL,
    ADD COLUMN IF NOT EXISTS removido_por   INT UNSIGNED NULL;

-- Chaves estrangeiras. A do animal deixa de ser ON DELETE CASCADE: excluir um
-- animal não apaga mais o histórico clínico (ele é só marcado como excluído).
ALTER TABLE vacinas DROP FOREIGN KEY IF EXISTS fk_vacinas_animal;
ALTER TABLE vacinas DROP FOREIGN KEY IF EXISTS fk_vacinas_veterinario;
ALTER TABLE vacinas DROP FOREIGN KEY IF EXISTS fk_vacinas_registrado;
ALTER TABLE vacinas
    ADD CONSTRAINT fk_vacinas_animal      FOREIGN KEY (animal_id)      REFERENCES animais (id)      ON DELETE RESTRICT,
    ADD CONSTRAINT fk_vacinas_veterinario FOREIGN KEY (veterinario_id) REFERENCES veterinarios (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_vacinas_registrado  FOREIGN KEY (registrado_por) REFERENCES usuarios (id)     ON DELETE SET NULL;

ALTER TABLE atendimentos DROP FOREIGN KEY IF EXISTS fk_atendimentos_animal;
ALTER TABLE atendimentos DROP FOREIGN KEY IF EXISTS fk_atendimentos_veterinario;
ALTER TABLE atendimentos DROP FOREIGN KEY IF EXISTS fk_atendimentos_registrado;
ALTER TABLE atendimentos
    ADD CONSTRAINT fk_atendimentos_animal      FOREIGN KEY (animal_id)      REFERENCES animais (id)      ON DELETE RESTRICT,
    ADD CONSTRAINT fk_atendimentos_veterinario FOREIGN KEY (veterinario_id) REFERENCES veterinarios (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_atendimentos_registrado  FOREIGN KEY (registrado_por) REFERENCES usuarios (id)     ON DELETE SET NULL;

ALTER TABLE pesagens DROP FOREIGN KEY IF EXISTS fk_pesagens_animal;
ALTER TABLE pesagens DROP FOREIGN KEY IF EXISTS fk_pesagens_registrado;
ALTER TABLE pesagens
    ADD CONSTRAINT fk_pesagens_animal     FOREIGN KEY (animal_id)      REFERENCES animais (id)  ON DELETE RESTRICT,
    ADD CONSTRAINT fk_pesagens_registrado FOREIGN KEY (registrado_por) REFERENCES usuarios (id) ON DELETE SET NULL;

-- =====================================================================
-- Dados iniciais
-- =====================================================================
-- Este bloco pode ser importado mais de uma vez sem duplicar nada.
--
-- Usuários de cada perfil para o primeiro acesso e para a apresentação.
-- Senha de todos: pawsafe123   (TROQUE depois do primeiro login)
--   admin@pawsafe.local        Administrador(a) — coordenação: tudo, usuários, caixa, relatório
--   tesouraria@pawsafe.local   Financeiro       — caixa: doações em dinheiro, despesas, saldo, orçamento
--   equipe@pawsafe.local       Equipe           — operação do dia a dia
--   veterinario@pawsafe.local  Veterinário(a)   — fichas clínicas, resgates, estoque
--   voluntario@pawsafe.local   Voluntário(a)    — consulta animais, resgates, consumo no estoque
-- O hash abaixo foi gerado com password_hash('pawsafe123', PASSWORD_BCRYPT).
INSERT INTO usuarios (nome, email, senha_hash, perfil, ativo) VALUES
('Administrador',     'admin@pawsafe.local',       '$2y$10$RLEeeR/uNXNV79HI1mARAOxuTT.v84iSwILru9oHIbRj2XxwABtI.', 'administrador', 1),
('Tesouraria',        'tesouraria@pawsafe.local',  '$2y$10$RLEeeR/uNXNV79HI1mARAOxuTT.v84iSwILru9oHIbRj2XxwABtI.', 'financeiro',    1),
('Equipe do Abrigo',  'equipe@pawsafe.local',      '$2y$10$RLEeeR/uNXNV79HI1mARAOxuTT.v84iSwILru9oHIbRj2XxwABtI.', 'equipe',        1),
('Dra. Marina Lopes', 'veterinario@pawsafe.local', '$2y$10$RLEeeR/uNXNV79HI1mARAOxuTT.v84iSwILru9oHIbRj2XxwABtI.', 'veterinario',   1),
('Voluntário Teste',  'voluntario@pawsafe.local',  '$2y$10$RLEeeR/uNXNV79HI1mARAOxuTT.v84iSwILru9oHIbRj2XxwABtI.', 'voluntario',    1)
ON DUPLICATE KEY UPDATE id = id;

-- Bancos importados antes do perfil Financeiro: a conta de teste da tesouraria
-- era administrador e passa a ser financeiro (só esta conta do seed).
UPDATE usuarios SET perfil = 'financeiro'
 WHERE email = 'tesouraria@pawsafe.local' AND perfil = 'administrador';


-- Dois veterinários de exemplo (o CRMV é único: reimportar não duplica).
INSERT IGNORE INTO veterinarios (nome, crmv, crmv_uf, vinculo, especialidade, clinica, telefone, email, ativo) VALUES
('Dra. Marina Lopes',   '12345', 'PR', 'Clínica parceira', 'Clínica geral', 'Clínica VidaPet', '(42) 99999-1234', 'marina@exemplo.com', 1),
('Dr. Henrique Farias', '23456', 'PR', 'Voluntário(a)',    'Felinos',       'Atende no abrigo', '(42) 99999-5678', 'henrique@exemplo.com', 1);

-- Um contribuinte de exemplo (pessoa jurídica, CNPJ de exemplo válido).
INSERT IGNORE INTO contribuintes (tipo, nome, documento, nome_fantasia, contato, telefone, email, cidade, uf, doador, fornecedor, ativo) VALUES
('Pessoa jurídica', 'Associação de Proteção Animal (exemplo)', '11222333000181', 'APA Guarapuava', 'Setor de parcerias', '(42) 3333-4444', 'contato@exemplo.org', 'Guarapuava', 'PR', 1, 0, 1);

-- Animais de exemplo: os mesmos 8 do protótipo (js/dados.js), com os mesmos ids,
-- para que Adoções, Resgates, Estoque e Relatório continuem batendo com a ficha.
-- INSERT IGNORE: reimportar não duplica nem sobrescreve o que já foi editado.
INSERT IGNORE INTO animais (id, nome, especie, raca, cor, idade, data_chegada, sexo, porte, status, foto, peso, vacinado, castrado, microchip, observacoes) VALUES
(1, 'Thor', 'Cão', 'Labrador', 'Dourado', '3 anos', '2026-03-14', 'Macho', 'Grande', 'Disponível', 'https://images.unsplash.com/photo-1552053831-71594a27632d?auto=format&fit=crop&w=900&q=80', 26.4, 1, 1, 0, 'Sociável e ativo. Gosta de passeios.'),
(2, 'Mia', 'Gato', 'Siamês', 'Creme e marrom', '2 anos', '2026-02-09', 'Fêmea', 'Pequeno', 'Disponível', 'https://images.unsplash.com/photo-1573865526739-10659f8f3bcf?auto=format&fit=crop&w=900&q=80', 4.2, 1, 1, 0, 'Tranquila e aparentemente saudável.'),
(3, 'Bolinha', 'Cão', 'Vira-lata', 'Branco e marrom', '1 ano', '2026-04-02', 'Macho', 'Médio', 'Em Tratamento', 'https://images.unsplash.com/photo-1543466835-00a7907e9de1?auto=format&fit=crop&w=900&q=80', 12.1, 0, 0, 0, 'Em acompanhamento veterinário.'),
(4, 'Nina', 'Gato', 'Persa', 'Caramelo', '4 anos', '2026-01-20', 'Fêmea', 'Médio', 'Em Lar Temporário', 'https://images.unsplash.com/photo-1574158622682-e40e69881006?auto=format&fit=crop&w=900&q=80', 3.9, 1, 1, 1, 'Em lar temporário.'),
(5, 'Rex', 'Cão', 'Pastor Alemão', 'Preto e caramelo', '5 anos', '2025-12-11', 'Macho', 'Grande', 'Adotado', 'https://images.unsplash.com/photo-1568572933382-74d440642117?auto=format&fit=crop&w=900&q=80', 31.5, 1, 1, 1, 'Adoção concluída.'),
(6, 'Pérola', 'Outros', 'Coelho angorá', 'Branco', '8 meses', '2026-05-02', 'Fêmea', 'Pequeno', 'Disponível', 'https://images.unsplash.com/photo-1591382386627-349b692688ff?auto=format&fit=crop&w=900&q=80', 1.8, 1, 0, 0, 'Coelha dócil.'),
(7, 'Mel', 'Cão', 'Golden Retriever', 'Dourado', '2 anos', '2026-04-12', 'Fêmea', 'Grande', 'Resgatado', 'https://images.unsplash.com/photo-1516734212186-a967f81ad0d7?auto=format&fit=crop&w=900&q=80', 24.7, 0, 0, 0, 'Resgate recente. Aguardando avaliação veterinária.'),
(8, 'Simba', 'Gato', 'Maine Coon', 'Laranja', '3 anos', '2026-02-18', 'Macho', 'Grande', 'Disponível', 'https://images.unsplash.com/photo-1514888286974-6c03e2ca1dba?auto=format&fit=crop&w=900&q=80', 6.2, 1, 1, 1, 'Sociável com pessoas.');

-- Registros clínicos de exemplo (só para o animal que ainda não tem nenhum).
INSERT INTO vacinas (animal_id, nome, data, proxima, lote, veterinario, veterinario_id)
SELECT * FROM (
    SELECT 1 AS animal_id, 'V8' AS nome, '2026-03-15' AS data, '2027-03-15' AS proxima, 'V8-2048' AS lote, 'Dra. Marina Lopes' AS veterinario, (SELECT id FROM veterinarios WHERE nome = 'Dra. Marina Lopes' LIMIT 1) AS veterinario_id
) AS v WHERE NOT EXISTS (SELECT 1 FROM vacinas WHERE animal_id = 1);
INSERT INTO atendimentos (animal_id, tipo, data, descricao, veterinario, veterinario_id, observacoes)
SELECT * FROM (
    SELECT 1 AS animal_id, 'Consulta' AS tipo, '2026-03-14' AS data, 'Avaliação geral de chegada' AS descricao, 'Dra. Marina Lopes' AS veterinario, (SELECT id FROM veterinarios WHERE nome = 'Dra. Marina Lopes' LIMIT 1) AS veterinario_id, 'Saúde geral boa.' AS observacoes
) AS h WHERE NOT EXISTS (SELECT 1 FROM atendimentos WHERE animal_id = 1);
INSERT INTO pesagens (animal_id, peso, data, nota)
SELECT * FROM (
    SELECT 1 AS animal_id, 26.4 AS peso, '2026-03-14' AS data, 'Avaliação inicial' AS nota
) AS w WHERE NOT EXISTS (SELECT 1 FROM pesagens WHERE animal_id = 1);
INSERT INTO vacinas (animal_id, nome, data, proxima, lote, veterinario, veterinario_id)
SELECT * FROM (
    SELECT 2 AS animal_id, 'Tríplice Felina' AS nome, '2026-02-10' AS data, '2027-02-10' AS proxima, 'TF-2026-220' AS lote, 'Dr. Henrique Farias' AS veterinario, (SELECT id FROM veterinarios WHERE nome = 'Dr. Henrique Farias' LIMIT 1) AS veterinario_id
    UNION ALL
    SELECT 2, 'Antirrábica', '2026-02-10', '2027-02-10', 'AR-2026-046', 'Dr. Henrique Farias', (SELECT id FROM veterinarios WHERE nome = 'Dr. Henrique Farias' LIMIT 1)
) AS v WHERE NOT EXISTS (SELECT 1 FROM vacinas WHERE animal_id = 2);
INSERT INTO atendimentos (animal_id, tipo, data, descricao, veterinario, veterinario_id, observacoes)
SELECT * FROM (
    SELECT 2 AS animal_id, 'Consulta' AS tipo, '2026-03-10' AS data, 'Retorno — avaliação nutricional' AS descricao, 'Dr. Henrique Farias' AS veterinario, (SELECT id FROM veterinarios WHERE nome = 'Dr. Henrique Farias' LIMIT 1) AS veterinario_id, 'Ganhou 400 g. Ótima evolução.' AS observacoes
    UNION ALL
    SELECT 2, 'Consulta', '2026-02-09', 'Avaliação geral de chegada', 'Dr. Henrique Farias', (SELECT id FROM veterinarios WHERE nome = 'Dr. Henrique Farias' LIMIT 1), 'Dieta de recuperação prescrita.'
) AS h WHERE NOT EXISTS (SELECT 1 FROM atendimentos WHERE animal_id = 2);
INSERT INTO pesagens (animal_id, peso, data, nota)
SELECT * FROM (
    SELECT 2 AS animal_id, 4.2 AS peso, '2026-03-10' AS data, 'Retorno' AS nota
    UNION ALL
    SELECT 2, 3.8, '2026-02-09', 'Chegada'
) AS w WHERE NOT EXISTS (SELECT 1 FROM pesagens WHERE animal_id = 2);
INSERT INTO atendimentos (animal_id, tipo, data, descricao, veterinario, veterinario_id, observacoes)
SELECT * FROM (
    SELECT 3 AS animal_id, 'Tratamento' AS tipo, '2026-04-02' AS data, 'Início de tratamento dermatológico' AS descricao, 'Dra. Marina Lopes' AS veterinario, (SELECT id FROM veterinarios WHERE nome = 'Dra. Marina Lopes' LIMIT 1) AS veterinario_id, 'Retorno agendado.' AS observacoes
) AS h WHERE NOT EXISTS (SELECT 1 FROM atendimentos WHERE animal_id = 3);
INSERT INTO pesagens (animal_id, peso, data, nota)
SELECT * FROM (
    SELECT 3 AS animal_id, 12.1 AS peso, '2026-04-02' AS data, 'Pesagem de chegada' AS nota
) AS w WHERE NOT EXISTS (SELECT 1 FROM pesagens WHERE animal_id = 3);
INSERT INTO vacinas (animal_id, nome, data, proxima, lote, veterinario, veterinario_id)
SELECT * FROM (
    SELECT 4 AS animal_id, 'Antirrábica' AS nome, '2026-01-20' AS data, '2027-01-20' AS proxima, 'AR-9012' AS lote, 'Dr. Henrique Farias' AS veterinario, (SELECT id FROM veterinarios WHERE nome = 'Dr. Henrique Farias' LIMIT 1) AS veterinario_id
) AS v WHERE NOT EXISTS (SELECT 1 FROM vacinas WHERE animal_id = 4);
INSERT INTO pesagens (animal_id, peso, data, nota)
SELECT * FROM (
    SELECT 4 AS animal_id, 3.9 AS peso, '2026-01-20' AS data, 'Chegada' AS nota
) AS w WHERE NOT EXISTS (SELECT 1 FROM pesagens WHERE animal_id = 4);
INSERT INTO atendimentos (animal_id, tipo, data, descricao, veterinario, veterinario_id, observacoes)
SELECT * FROM (
    SELECT 5 AS animal_id, 'Adoção' AS tipo, '2025-12-20' AS data, 'Adoção concluída' AS descricao, 'Equipe PAWSAFE' AS veterinario, (SELECT id FROM veterinarios WHERE nome = 'Equipe PAWSAFE' LIMIT 1) AS veterinario_id, 'Termo arquivado.' AS observacoes
) AS h WHERE NOT EXISTS (SELECT 1 FROM atendimentos WHERE animal_id = 5);
INSERT INTO pesagens (animal_id, peso, data, nota)
SELECT * FROM (
    SELECT 5 AS animal_id, 31.5 AS peso, '2025-12-11' AS data, 'Chegada' AS nota
) AS w WHERE NOT EXISTS (SELECT 1 FROM pesagens WHERE animal_id = 5);
INSERT INTO pesagens (animal_id, peso, data, nota)
SELECT * FROM (
    SELECT 6 AS animal_id, 1.8 AS peso, '2026-05-02' AS data, 'Chegada' AS nota
) AS w WHERE NOT EXISTS (SELECT 1 FROM pesagens WHERE animal_id = 6);
INSERT INTO atendimentos (animal_id, tipo, data, descricao, veterinario, veterinario_id, observacoes)
SELECT * FROM (
    SELECT 7 AS animal_id, 'Resgate' AS tipo, '2026-04-12' AS data, 'Resgate em área urbana' AS descricao, 'Equipe PAWSAFE' AS veterinario, (SELECT id FROM veterinarios WHERE nome = 'Equipe PAWSAFE' LIMIT 1) AS veterinario_id, 'Encaminhada para avaliação.' AS observacoes
) AS h WHERE NOT EXISTS (SELECT 1 FROM atendimentos WHERE animal_id = 7);
INSERT INTO pesagens (animal_id, peso, data, nota)
SELECT * FROM (
    SELECT 7 AS animal_id, 24.7 AS peso, '2026-04-12' AS data, 'Chegada' AS nota
) AS w WHERE NOT EXISTS (SELECT 1 FROM pesagens WHERE animal_id = 7);
INSERT INTO vacinas (animal_id, nome, data, proxima, lote, veterinario, veterinario_id)
SELECT * FROM (
    SELECT 8 AS animal_id, 'Tríplice Felina' AS nome, '2026-02-18' AS data, '2027-02-18' AS proxima, 'TF-2210' AS lote, 'Dr. Henrique Farias' AS veterinario, (SELECT id FROM veterinarios WHERE nome = 'Dr. Henrique Farias' LIMIT 1) AS veterinario_id
) AS v WHERE NOT EXISTS (SELECT 1 FROM vacinas WHERE animal_id = 8);
INSERT INTO pesagens (animal_id, peso, data, nota)
SELECT * FROM (
    SELECT 8 AS animal_id, 6.2 AS peso, '2026-02-18' AS data, 'Chegada' AS nota
) AS w WHERE NOT EXISTS (SELECT 1 FROM pesagens WHERE animal_id = 8);

-- Adotantes de exemplo (os processos de adoção de exemplo, mais abaixo, apontam para estes ids).
INSERT IGNORE INTO adotantes (id, nome, cpf, nascimento, telefone, email, rua, numero, bairro, cidade, tipo_moradia, propriedade, tem_quintal, tem_telas, moradores, tem_criancas, outros_animais, horas_sozinho, experiencia, motivacao, consentimento, consentimento_em, criado_em) VALUES
(1, 'Carlos Mendes', '52998224725', '1988-05-14', '(42) 99912-3456', 'carlos.mendes@email.com', 'Rua XV de Novembro', '1240', 'Centro', 'Guarapuava - PR', 'Casa', 'Própria', 1, 0, 3, 1, 'Uma gata castrada', 4, 'Já teve cães de grande porte.', 'Família procura um cão companheiro para as crianças.', 1, '2025-12-10 10:00:00', '2025-12-10 10:00:00'),
(2, 'Fernanda Lima', '31298765455', '1995-09-02', '(42) 99845-1122', 'fernanda.lima@email.com', 'Rua Saldanha Marinho', '310', 'Trianon', 'Guarapuava - PR', 'Casa', 'Alugada', 1, 0, 2, 0, NULL, 6, 'Primeiro animal.', 'Quer um cão ativo para acompanhar nas caminhadas.', 1, '2026-10-01 10:00:00', '2026-10-01 10:00:00'),
(3, 'Juliana Alves', '47123659864', '1990-01-23', '(42) 99734-8890', 'juliana.alves@email.com', 'Rua Pedro Alves', '85', 'Bairro Santa Cruz', 'Guarapuava - PR', 'Apartamento', 'Própria', 0, 1, 1, 0, NULL, 8, 'Já teve gatos.', 'Mora sozinha e quer um gato tranquilo.', 1, '2026-10-14 10:00:00', '2026-10-14 10:00:00');

-- Voluntários de exemplo (os nomes batem com os responsáveis dos resgates).
INSERT IGNORE INTO voluntarios (id, nome, email, telefone, funcao, status, habilidades, experiencia, dias, turnos, observacoes, origem, consentimento, consentimento_em, data_cadastro) VALUES
(1, 'Renata Oliveira', 'renata.oliveira@email.com', '(42) 99901-2233', 'Administração', 'Ativo', 'Resgate,Redes sociais,Arrecadação', 'Coordena a organização desde a fundação.', 'Seg,Ter,Qua,Qui,Sex', 'Manhã,Tarde', NULL, 'Cadastro interno', 1, '2025-03-01 10:00:00', '2025-03-01'),
(2, 'Marcos Ribeiro', 'marcos.ribeiro@email.com', '(42) 99812-4455', 'Voluntário', 'Ativo', 'Resgate,Transporte', 'Tem caminhonete e ajuda nos resgates de fim de semana.', 'Qua,Sáb,Dom', 'Manhã,Tarde', NULL, 'Formulário', 1, '2025-08-12 10:00:00', '2025-08-12'),
(3, 'Ana Paula Souza', 'anapaula.souza@email.com', '(42) 99733-6677', 'Coordenação', 'Ativo', 'Resgate,Cuidados e limpeza,Lar temporário', 'Já foi lar temporário de mais de 20 gatos.', 'Seg,Qua,Sex', 'Tarde,Noite', 'Responsável pela escala de limpeza.', 'Formulário', 1, '2025-06-20 10:00:00', '2025-06-20'),
(4, 'Dra. Marina Lopes', 'marina.lopes@email.com', '(42) 99654-8899', 'Veterinário(a)', 'Ativo', 'Cuidados veterinários', 'Médica-veterinária, atende os animais da organização.', 'Ter,Qui', 'Manhã', NULL, 'Cadastro interno', 1, '2025-04-10 10:00:00', '2025-04-10'),
(5, 'Dr. Henrique Farias', 'henrique.farias@email.com', '(42) 99545-1010', 'Veterinário(a)', 'Ativo', 'Cuidados veterinários', 'Médico-veterinário, foco em felinos.', 'Seg,Sex', 'Tarde', NULL, 'Cadastro interno', 1, '2025-09-02 10:00:00', '2025-09-02'),
(6, 'Paulo Henrique Lima', 'paulo.lima@email.com', '(42) 99476-2020', 'Voluntário', 'Inativo', 'Cuidados e limpeza', NULL, 'Sáb', 'Manhã', 'Mudou de cidade em agosto de 2026.', 'Formulário', 1, '2025-11-15 10:00:00', '2025-11-15'),
(7, 'Bruna Carvalho', 'bruna.carvalho@email.com', '(42) 99367-3030', 'Voluntário', 'Interessado', 'Redes sociais,Eventos e feiras', 'Ajudou a organizar uma feira de adoção na faculdade.', 'Sáb', 'Manhã,Tarde', NULL, 'Formulário', 1, '2026-10-24 10:00:00', '2026-10-24'),
(8, 'Diego Martins', 'diego.martins@email.com', '(42) 99258-4040', 'Voluntário', 'Interessado', 'Transporte,Resgate', 'Tem carro e já levou animais à clínica para uma vizinha.', 'Dom', 'Manhã', NULL, 'Formulário', 1, '2026-10-27 10:00:00', '2026-10-27');

-- Resgates de exemplo, os animais acolhidos e a linha do tempo de cada um.
INSERT IGNORE INTO resgates (id, data, rua, numero, bairro, cidade, referencia, especie, quantidade, prioridade, descricao, responsavel_id, informante, etapa, encerrado_em) VALUES
(1, '2026-04-02', 'Rua Coronel Saldanha', NULL, 'Batel', 'Guarapuava - PR', 'Terreno baldio ao lado do mercado', 'Cão', 1, 'Alta', 'Cão abandonado em terreno baldio, com feridas na pele e muito magro.', 2, 'Vizinha (ligação)', 'Concluído', '2026-04-02'),
(2, '2026-04-12', 'Avenida Manoel Ribas', '2100', 'Primavera', 'Guarapuava - PR', 'Próximo ao ponto de ônibus', 'Cão', 1, 'Média', 'Cadela assustada vagando em avenida movimentada, sem coleira.', 1, NULL, 'Concluído', '2026-04-12'),
(3, '2026-09-08', 'Rua Benjamin Constant', '455', 'Vila Carli', 'Guarapuava - PR', 'Telhado de uma loja', 'Gato', 1, 'Média', 'Gato preso no telhado de um comércio havia dois dias.', 2, 'Dono da loja', 'Sem sucesso', '2026-09-09'),
(4, '2026-10-18', 'Rua XV de Novembro', '980', 'Centro', 'Guarapuava - PR', 'Calçada em frente à farmácia', 'Gato', 4, 'Crítica', 'Ninhada de filhotes de gato abandonada em uma caixa de papelão.', 3, 'Post no Instagram', 'Em atendimento', NULL),
(5, '2026-10-20', 'Rua Pedro Siqueira', NULL, 'Boqueirão', 'Guarapuava - PR', 'Perto da escola municipal', 'Cão', 1, 'Alta', 'Cão sem identificação, mancando da pata traseira.', 1, NULL, 'Pendente', NULL),
(6, '2026-10-27', 'Rua das Hortênsias', '77', 'Morro Alto', 'Guarapuava - PR', NULL, 'Cão', 1, 'Alta', 'Denúncia de cão acorrentado sem água e sem abrigo.', 3, 'Denúncia anônima', 'Pendente', NULL);
INSERT IGNORE INTO resgate_animais (resgate_id, animal_id) VALUES
(1, 3),
(2, 7);
INSERT IGNORE INTO resgate_historico (id, resgate_id, data, etapa, texto) VALUES
(1, 1, '2026-04-02', 'Pendente', 'Ocorrência registrada.'),
(2, 1, '2026-04-02', 'Concluído', 'Animal recolhido e levado para avaliação veterinária.'),
(3, 2, '2026-04-12', 'Pendente', 'Ocorrência registrada.'),
(4, 2, '2026-04-12', 'Concluído', 'Cadela recolhida com segurança.'),
(5, 3, '2026-09-08', 'Pendente', 'Ocorrência registrada.'),
(6, 3, '2026-09-09', 'Sem sucesso', 'O gato desceu sozinho antes da chegada da equipe.'),
(7, 4, '2026-10-18', 'Pendente', 'Ocorrência registrada.'),
(8, 4, '2026-10-18', 'Em atendimento', 'Equipe a caminho. Filhotes aparentam ter menos de um mês.'),
(9, 5, '2026-10-20', 'Pendente', 'Ocorrência registrada.'),
(10, 6, '2026-10-27', 'Pendente', 'Ocorrência registrada.');

-- Processos de adoção de exemplo (animais e adotantes de exemplo acima).
INSERT IGNORE INTO adocoes (id, animal_id, adotante_id, etapa, aberto_em, encerrado_em, entrevista, visita, documentos, termo) VALUES
(1, 5, 1, 'Concluída', '2025-12-12', '2025-12-20', 1, 1, 1, 1),
(2, 1, 2, 'Em análise', '2026-10-02', NULL, 1, 0, 0, 0),
(3, 8, 3, 'Novo', '2026-10-15', NULL, 0, 0, 0, 0);
INSERT IGNORE INTO adocao_historico (id, adocao_id, data, etapa, texto) VALUES
(1, 1, '2025-12-12', 'Novo', 'Processo aberto.'),
(2, 1, '2025-12-13', 'Em análise', 'Entrevista agendada.'),
(3, 1, '2025-12-17', 'Aprovada', 'Residência adequada, família preparada.'),
(4, 1, '2025-12-20', 'Concluída', 'Animal entregue. Termo arquivado.'),
(5, 2, '2026-10-02', 'Novo', 'Processo aberto.'),
(6, 2, '2026-10-05', 'Em análise', 'Entrevista feita. Falta agendar a visita.'),
(7, 3, '2026-10-15', 'Novo', 'Processo aberto.');

-- Financeiro de exemplo: doações, despesas, orçamento mensal e saldo inicial.
INSERT IGNORE INTO doacoes (id, data, origem, doador, tipo, valor, forma_pagamento, item, quantidade, unidade, observacoes) VALUES
(1, '2026-08-05', 'Pessoa física', 'Carlos Mendes', 'Financeira', 150, 'PIX', NULL, NULL, NULL, NULL),
(2, '2026-08-20', 'Pessoa jurídica', 'Agropecuária Campo Verde Ltda.', 'Material', NULL, NULL, 'Ração para cães adultos', 50, 'kg', NULL),
(3, '2026-09-03', 'Pessoa física', NULL, 'Financeira', 80, 'Dinheiro', NULL, NULL, NULL, 'Caixinha da feira de adoção.'),
(4, '2026-09-15', 'Pessoa jurídica', 'Clínica Veterinária Bem-Estar', 'Material', NULL, NULL, 'Vermífugo', 20, 'un', NULL),
(5, '2026-10-02', 'Pessoa jurídica', 'Supermercado Guará', 'Financeira', 500, 'Transferência', NULL, NULL, NULL, 'Campanha do troco solidário.'),
(6, '2026-10-10', 'Pessoa física', 'Fernanda Lima', 'Financeira', 120, 'PIX', NULL, NULL, NULL, NULL),
(7, '2026-10-18', 'Pessoa física', 'Juliana Alves', 'Material', NULL, NULL, 'Areia sanitária', 15, 'kg', NULL),
(8, '2026-10-25', 'Pessoa física', NULL, 'Financeira', 930, 'PIX', NULL, NULL, NULL, 'Vaquinha on-line para a ninhada do RES-0004.');
INSERT IGNORE INTO despesas (id, data, categoria, descricao, valor, pago_a, animal_id, observacoes) VALUES
(1, '2026-08-10', 'Veterinário', 'Consulta e exames — Bolinha', 260, 'Clínica Veterinária Bem-Estar', 3, NULL),
(2, '2026-09-05', 'Medicamentos', 'Antibiótico e pomada dermatológica', 95, 'Farmácia Veterinária Centro', NULL, NULL),
(3, '2026-09-22', 'Ração e alimentação', 'Ração para gatos (25 kg)', 180, 'Agropecuária Campo Verde Ltda.', NULL, NULL),
(4, '2026-10-05', 'Veterinário', 'Castração — Simba', 350, 'Clínica Veterinária Bem-Estar', 8, NULL),
(5, '2026-10-20', 'Transporte', 'Combustível para resgates', 120, 'Posto Bela Vista', NULL, NULL);
INSERT IGNORE INTO orcamentos (categoria, valor) VALUES
('Veterinário', 600),
('Medicamentos', 200),
('Ração e alimentação', 400),
('Higiene e limpeza', 100),
('Transporte', 150),
('Manutenção', 100),
('Outros', 100);
INSERT IGNORE INTO saldo_inicial (id, valor, data) VALUES
(1, 400, '2026-08-01');

-- Estoque de exemplo: itens, embalagens e movimentações (o saldo sai delas).
INSERT IGNORE INTO estoque_itens (id, nome, categoria, unidade, minimo, controla_validade, observacoes, ativo) VALUES
(1, 'Ração cão adulto', 'Ração', 'kg', 30, 1, 'Consumo diário do canil.', 1),
(2, 'Ração gato adulto', 'Ração', 'kg', 10, 1, NULL, 1),
(3, 'Ração filhote', 'Ração', 'kg', 8, 1, 'Cães e gatos até 1 ano.', 1),
(4, 'Vacina V8 (polivalente)', 'Vacina', 'un', 10, 1, '1 unidade = 1 dose. Manter refrigerada.', 1),
(5, 'Vacina antirrábica', 'Vacina', 'un', 10, 1, '1 unidade = 1 dose. Manter refrigerada.', 1),
(6, 'Vermífugo (comprimido)', 'Medicamento', 'un', 15, 1, NULL, 1),
(7, 'Antipulgas (pipeta)', 'Medicamento', 'un', 10, 1, NULL, 1),
(8, 'Amoxicilina suspensão oral', 'Medicamento', 'mL', 60, 1, 'Somente com prescrição veterinária.', 1),
(9, 'Desinfetante', 'Higiene e limpeza', 'L', 10, 0, NULL, 1),
(10, 'Areia sanitária', 'Higiene e limpeza', 'kg', 12, 0, NULL, 1),
(11, 'Tapete higiênico', 'Higiene e limpeza', 'un', 30, 0, NULL, 1),
(12, 'Coleira', 'Utensílio', 'un', 5, 0, 'Entregue junto com o animal na adoção.', 1);
INSERT IGNORE INTO estoque_embalagens (id, item_id, nome, tamanho, ordem) VALUES
(1, 1, 'Saco 15 kg', 15, 0),
(2, 1, 'Saco 25 kg', 25, 1),
(3, 2, 'Saco 10 kg', 10, 0),
(4, 3, 'Saco 3 kg', 3, 0),
(5, 4, 'Caixa 10 doses', 10, 0),
(6, 6, 'Caixa 4 comprimidos', 4, 0),
(7, 8, 'Frasco 60 mL', 60, 0),
(8, 9, 'Galão 5 L', 5, 0),
(9, 10, 'Pacote 4 kg', 4, 0),
(10, 11, 'Pacote 30 un', 30, 0);
INSERT IGNORE INTO estoque_movimentacoes (id, item_id, tipo, motivo, quantidade, data, embalagem_rotulo, usuario_nome, animal_id, parte, observacao, estorno_de, estornado_por) VALUES
(1, 8, 'entrada', 'doacao', 120, '2026-07-20', '2 × Frasco 60 mL', 'Renata Oliveira', NULL, 'Doação anônima', NULL, NULL, NULL),
(2, 12, 'entrada', 'doacao', 10, '2026-08-15', NULL, 'Renata Oliveira', NULL, 'Pet Shop Amigo Fiel', NULL, NULL, NULL),
(3, 5, 'entrada', 'doacao', 15, '2026-08-30', NULL, 'Renata Oliveira', NULL, 'Clínica Veterinária São Francisco', NULL, NULL, NULL),
(4, 8, 'saida', 'uso_animal', 40, '2026-09-02', NULL, 'Marcos Ribeiro', 3, NULL, 'Tratamento de pele, 10 dias.', NULL, NULL),
(5, 9, 'entrada', 'doacao', 20, '2026-09-05', '4 × Galão 5 L', 'Renata Oliveira', NULL, 'Supermercado Bom Preço', NULL, NULL, NULL),
(6, 4, 'entrada', 'compra', 20, '2026-09-10', '2 × Caixa 10 doses', 'Renata Oliveira', NULL, 'Distribuidora VetSul', NULL, NULL, NULL),
(7, 10, 'entrada', 'doacao', 16, '2026-09-12', '4 × Pacote 4 kg', 'Renata Oliveira', NULL, 'Campanha de arrecadação', NULL, NULL, NULL),
(8, 5, 'saida', 'uso_animal', 1, '2026-09-15', NULL, 'Ana Paula Souza', 7, NULL, NULL, NULL, NULL),
(9, 7, 'entrada', 'compra', 24, '2026-09-18', NULL, 'Renata Oliveira', NULL, 'Distribuidora VetSul', NULL, NULL, NULL),
(10, 1, 'entrada', 'doacao', 60, '2026-09-20', '4 × Saco 15 kg', 'Renata Oliveira', NULL, 'Agropecuária Campos Gerais', NULL, NULL, NULL),
(11, 9, 'saida', 'consumo', 5, '2026-09-20', NULL, 'Marcos Ribeiro', NULL, NULL, NULL, NULL, NULL),
(12, 12, 'saida', 'consumo', 2, '2026-09-22', NULL, 'Renata Oliveira', NULL, NULL, 'Entregues junto com animais adotados.', NULL, NULL),
(13, 2, 'entrada', 'doacao', 30, '2026-09-25', '3 × Saco 10 kg', 'Renata Oliveira', NULL, 'Agropecuária Campos Gerais', NULL, NULL, NULL),
(14, 10, 'saida', 'consumo', 8, '2026-09-30', NULL, 'Ana Paula Souza', NULL, NULL, NULL, NULL, NULL),
(15, 6, 'entrada', 'doacao', 40, '2026-10-01', '10 × Caixa 4 comprimidos', 'Renata Oliveira', NULL, 'Clínica Veterinária São Francisco', NULL, NULL, NULL),
(16, 3, 'entrada', 'compra', 9, '2026-10-02', '3 × Saco 3 kg', 'Renata Oliveira', NULL, 'Agropecuária Campos Gerais', NULL, NULL, NULL),
(17, 11, 'entrada', 'doacao', 90, '2026-10-03', '3 × Pacote 30 un', 'Renata Oliveira', NULL, 'Doação anônima', NULL, NULL, NULL),
(18, 4, 'saida', 'uso_animal', 1, '2026-10-05', NULL, 'Ana Paula Souza', 7, NULL, NULL, NULL, NULL),
(19, 5, 'saida', 'uso_animal', 1, '2026-10-05', NULL, 'Ana Paula Souza', 8, NULL, NULL, NULL, NULL),
(20, 12, 'saida', 'perda', 1, '2026-10-05', NULL, 'Renata Oliveira', NULL, NULL, 'Fivela quebrada.', NULL, NULL),
(21, 1, 'saida', 'consumo', 21, '2026-10-06', NULL, 'Marcos Ribeiro', NULL, NULL, 'Consumo semanal do canil.', NULL, NULL),
(22, 2, 'saida', 'consumo', 6, '2026-10-08', NULL, 'Marcos Ribeiro', NULL, NULL, NULL, NULL, NULL),
(23, 6, 'saida', 'consumo', 6, '2026-10-10', NULL, 'Ana Paula Souza', NULL, NULL, 'Vermifugação dos animais do canil.', NULL, NULL),
(24, 9, 'saida', 'consumo', 5, '2026-10-10', NULL, 'Marcos Ribeiro', NULL, NULL, NULL, NULL, NULL),
(25, 7, 'saida', 'consumo', 4, '2026-10-12', NULL, 'Ana Paula Souza', NULL, NULL, 'Aplicação mensal no canil.', NULL, NULL),
(26, 1, 'saida', 'consumo', 21, '2026-10-13', NULL, 'Marcos Ribeiro', NULL, NULL, 'Consumo semanal do canil.', NULL, NULL),
(27, 1, 'entrada', 'compra', 30, '2026-10-15', '2 × Saco 15 kg', 'Renata Oliveira', NULL, 'Agropecuária Campos Gerais', NULL, NULL, 28),
(28, 1, 'saida', 'estorno', 30, '2026-10-15', NULL, 'Renata Oliveira', NULL, NULL, 'Lançado com a embalagem errada: eram sacos de 25 kg.', 27, NULL),
(29, 1, 'entrada', 'compra', 50, '2026-10-15', '2 × Saco 25 kg', 'Renata Oliveira', NULL, 'Agropecuária Campos Gerais', NULL, NULL, NULL),
(30, 11, 'saida', 'consumo', 30, '2026-10-17', NULL, 'Ana Paula Souza', NULL, NULL, NULL, NULL, NULL),
(31, 3, 'saida', 'consumo', 3, '2026-10-19', NULL, 'Ana Paula Souza', NULL, NULL, 'Ninhada resgatada (RES-0004).', NULL, NULL),
(32, 1, 'saida', 'consumo', 21, '2026-10-20', NULL, 'Marcos Ribeiro', NULL, NULL, 'Consumo semanal do canil.', NULL, NULL),
(33, 10, 'saida', 'consumo', 8, '2026-10-20', NULL, 'Ana Paula Souza', NULL, NULL, NULL, NULL, NULL),
(34, 9, 'entrada', 'compra', 10, '2026-10-20', '2 × Galão 5 L', 'Renata Oliveira', NULL, 'Supermercado Bom Preço', NULL, NULL, NULL),
(35, 4, 'saida', 'uso_animal', 1, '2026-10-21', NULL, 'Ana Paula Souza', 3, NULL, NULL, NULL, NULL),
(36, 5, 'saida', 'uso_animal', 1, '2026-10-21', NULL, 'Ana Paula Souza', 2, NULL, NULL, NULL, NULL),
(37, 2, 'saida', 'consumo', 6, '2026-10-22', NULL, 'Marcos Ribeiro', NULL, NULL, NULL, NULL, NULL),
(38, 6, 'saida', 'consumo', 8, '2026-10-24', NULL, 'Ana Paula Souza', NULL, NULL, NULL, NULL, NULL),
(39, 8, 'entrada', 'compra', 120, '2026-10-25', '2 × Frasco 60 mL', 'Renata Oliveira', NULL, 'Distribuidora VetSul', NULL, NULL, NULL),
(40, 3, 'saida', 'consumo', 2, '2026-10-26', NULL, 'Ana Paula Souza', NULL, NULL, NULL, NULL, NULL),
(41, 1, 'saida', 'consumo', 21, '2026-10-27', NULL, 'Marcos Ribeiro', NULL, NULL, 'Consumo semanal do canil.', NULL, NULL),
(42, 7, 'saida', 'consumo', 3, '2026-10-28', NULL, 'Ana Paula Souza', NULL, NULL, NULL, NULL, NULL),
(43, 8, 'saida', 'uso_animal', 20, '2026-10-28', NULL, 'Marcos Ribeiro', 3, NULL, NULL, NULL, NULL),
(44, 1, 'entrada', 'doacao', 45, '2026-10-30', '3 × Saco 15 kg', 'Renata Oliveira', NULL, 'Feira de adoção (arrecadação)', NULL, NULL, NULL),
(45, 9, 'saida', 'consumo', 3, '2026-10-30', NULL, 'Marcos Ribeiro', NULL, NULL, NULL, NULL, NULL),
(46, 11, 'saida', 'consumo', 20, '2026-10-31', NULL, 'Ana Paula Souza', NULL, NULL, NULL, NULL, NULL),
(47, 2, 'saida', 'consumo', 5, '2026-11-01', NULL, 'Marcos Ribeiro', NULL, NULL, NULL, NULL, NULL);
INSERT IGNORE INTO estoque_mov_lotes (id, movimentacao_id, lote, validade, quantidade) VALUES
(1, 1, 'AMX-1102', '2026-10-31', 120),
(2, 3, 'RAB-311', '2027-08-31', 15),
(3, 4, 'AMX-1102', '2026-10-31', 40),
(4, 6, 'V8-2048', '2026-11-25', 20),
(5, 8, 'RAB-311', '2027-08-31', 1),
(6, 9, 'AP-5531', '2027-09-30', 24),
(7, 10, 'RC-0925', '2027-03-10', 60),
(8, 13, 'RG-0925', '2027-02-15', 30),
(9, 15, 'VM-077', '2028-01-31', 40),
(10, 16, 'RF-1002', '2027-01-20', 9),
(11, 18, 'V8-2048', '2026-11-25', 1),
(12, 19, 'RAB-311', '2027-08-31', 1),
(13, 21, 'RC-0925', '2027-03-10', 21),
(14, 22, 'RG-0925', '2027-02-15', 6),
(15, 23, 'VM-077', '2028-01-31', 6),
(16, 25, 'AP-5531', '2027-09-30', 4),
(17, 26, 'RC-0925', '2027-03-10', 21),
(18, 27, 'RC-1015', '2027-05-20', 30),
(19, 28, 'RC-1015', '2027-05-20', 30),
(20, 29, 'RC-1015', '2027-05-20', 50),
(21, 31, 'RF-1002', '2027-01-20', 3),
(22, 32, 'RC-0925', '2027-03-10', 18),
(23, 32, 'RC-1015', '2027-05-20', 3),
(24, 35, 'V8-2048', '2026-11-25', 1),
(25, 36, 'RAB-311', '2027-08-31', 1),
(26, 37, 'RG-0925', '2027-02-15', 6),
(27, 38, 'VM-077', '2028-01-31', 8),
(28, 39, 'AMX-2210', '2027-04-30', 120),
(29, 40, 'RF-1002', '2027-01-20', 2),
(30, 41, 'RC-1015', '2027-05-20', 21),
(31, 42, 'AP-5531', '2027-09-30', 3),
(32, 43, 'AMX-2210', '2027-04-30', 20),
(33, 44, 'RC-1030', '2027-06-15', 45),
(34, 47, 'RG-0925', '2027-02-15', 5);

-- Configuração do relatório: valores de EXEMPLO (ajuste em "Configurar relatório").
INSERT IGNORE INTO relatorio_configuracao (id, ong_nome, ong_cnpj, ong_endereco, ong_cidade, ong_telefone, ong_email, representante, representante_cargo, encarregado_nome, encarregado_email, recurso_publico, instrumento, concedente, objeto, vigencia_inicio, vigencia_fim, meta_resgates, meta_adocoes, meta_vacinas, meta_atendimentos) VALUES
(1, 'Associação de Proteção Animal (exemplo)', '00.000.000/0001-00', 'Rua XV de Novembro, 1000 — Centro', 'Guarapuava - PR', '(42) 3000-0000', 'contato@ong-exemplo.org.br', 'Renata Oliveira', 'Presidente', 'Renata Oliveira', 'privacidade@ong-exemplo.org.br', 1, 'Termo de Colaboração nº 000/2026 (exemplo)', 'Prefeitura Municipal de Guarapuava — Secretaria Municipal de Meio Ambiente', 'Resgate, tratamento veterinário e encaminhamento para adoção responsável de cães e gatos em situação de vulnerabilidade.', '2026-01-01', '2026-12-31', 2, 2, 4, 3);
