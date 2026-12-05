-- Estrutura do banco + serviços iniciais.
-- O MySQL executa este arquivo sozinho na primeira vez que o container sobe.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS usuarios (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nome       VARCHAR(100) NOT NULL,
  email      VARCHAR(150) NOT NULL,
  telefone   VARCHAR(20)  NOT NULL DEFAULT '',
  observacoes VARCHAR(1000) NOT NULL DEFAULT '',  -- informações importantes que a cliente escreve no perfil (alergias, lesões...)
  senha_hash VARCHAR(255) NOT NULL,
  papel      ENUM('cliente', 'admin') NOT NULL DEFAULT 'cliente',
  criado_em  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_usuarios_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS servicos (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nome           VARCHAR(100) NOT NULL,
  descricao      VARCHAR(500) NOT NULL DEFAULT '',
  duracao_min    SMALLINT UNSIGNED NOT NULL,
  preco_centavos INT UNSIGNED NOT NULL,
  ativo          TINYINT(1) NOT NULL DEFAULT 1,
  imagem_id      INT UNSIGNED NULL            -- foto do serviço (tabela imagens); vazio = imagem padrão
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- duracao e preço são copiados para o agendamento: se o preço mudar depois,
-- o histórico de ganhos continua correto.
-- inicio_ativo é uma coluna calculada: só tem valor enquanto a sessão está "agendado".
-- O índice único nela é a rede de segurança que impede duas sessões ativas
-- começando no mesmo minuto (cancelada/concluída não conta).
CREATE TABLE IF NOT EXISTS agendamentos (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  usuario_id     INT UNSIGNED NOT NULL,
  servico_id     INT UNSIGNED NOT NULL,
  inicio         DATETIME NOT NULL,
  fim            DATETIME NOT NULL,
  duracao_min    SMALLINT UNSIGNED NOT NULL,
  preco_centavos INT UNSIGNED NOT NULL,
  status         ENUM('agendado', 'concluido', 'cancelado') NOT NULL DEFAULT 'agendado',
  criado_em      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  lembrete_em    DATETIME NULL,               -- quando a Kemily enviou o lembrete pelo WhatsApp (vazio = ainda não enviou)
  inicio_ativo   DATETIME GENERATED ALWAYS AS (CASE WHEN status = 'agendado' THEN inicio ELSE NULL END) STORED,
  UNIQUE KEY uq_um_agendamento_por_horario (inicio_ativo),
  KEY idx_agendamentos_inicio (inicio),
  KEY idx_agendamentos_usuario (usuario_id),
  CONSTRAINT fk_agendamentos_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id),
  CONSTRAINT fk_agendamentos_servico FOREIGN KEY (servico_id) REFERENCES servicos (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Folgas, férias, consultas pessoais: períodos em que ninguém consegue agendar.
CREATE TABLE IF NOT EXISTS bloqueios (
  id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  inicio DATETIME NOT NULL,
  fim    DATETIME NOT NULL,
  motivo VARCHAR(200) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fotos enviadas pelo painel (serviços e "Sobre mim"). Ficam no banco para entrarem no backup.
CREATE TABLE IF NOT EXISTS imagens (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  mime      VARCHAR(30) NOT NULL,
  dados     MEDIUMBLOB NOT NULL,
  criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Textos e avisos que a Kemily edita no painel: texto do "Sobre mim", foto, férias, versão do banco.
CREATE TABLE IF NOT EXISTS configuracoes (
  chave VARCHAR(50) NOT NULL PRIMARY KEY,
  valor TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cursos e formações mostrados em "Sobre mim" (ordem = posição na lista).
CREATE TABLE IF NOT EXISTS cursos (
  id      INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  titulo  VARCHAR(150) NOT NULL,
  detalhe VARCHAR(200) NOT NULL DEFAULT '',
  ordem   INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dias e horários em que a Kemily atende (uma linha por dia da semana, 0 = domingo ... 6 = sábado).
-- Ela muda isso no painel (aba "Horários"). A tabela começa vazia: na primeira vez o sistema
-- preenche com segunda a sexta, 08:00 às 17:00 (ou os valores ABRE/FECHA do arquivo .env).
-- pausa_ini/pausa_fim são opcionais (ex.: almoço): nada é agendado nesse intervalo.
CREATE TABLE IF NOT EXISTS expediente (
  dia_semana TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  ativo      TINYINT(1) NOT NULL DEFAULT 0,
  abre       CHAR(5) NOT NULL DEFAULT '08:00',
  fecha      CHAR(5) NOT NULL DEFAULT '17:00',
  pausa_ini  CHAR(5) NULL,
  pausa_fim  CHAR(5) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessoes (
  token_hash CHAR(64) NOT NULL PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  expira_em  DATETIME NOT NULL,   -- sempre em UTC
  CONSTRAINT fk_sessoes_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Freia quem tenta adivinhar senhas (máx. 10 erros a cada 15 minutos)
CREATE TABLE IF NOT EXISTS tentativas_login (
  chave       CHAR(64) NOT NULL PRIMARY KEY,
  n           INT UNSIGNED NOT NULL,
  reinicia_em DATETIME NOT NULL   -- sempre em UTC
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO servicos (nome, descricao, duracao_min, preco_centavos) VALUES
  ('Massagem relaxante',   'Técnica suave para alívio do estresse, tensões musculares e relaxamento profundo.', 50, 12000),
  ('Massagem terapêutica', 'Focada no alívio de dores crônicas, nós de tensão e reabilitação muscular.', 60, 15000),
  ('Drenagem linfática',   'Estimula o sistema linfático, reduzindo a retenção de líquidos e o inchaço.', 50, 13000);
