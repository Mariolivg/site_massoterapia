-- Banco separado só para os testes automáticos (não mexe nos dados reais).
-- Roda uma única vez, quando o MySQL é criado pela primeira vez.
CREATE DATABASE IF NOT EXISTS site_massoterapia_teste
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON site_massoterapia_teste.* TO 'app'@'%';
FLUSH PRIVILEGES;
