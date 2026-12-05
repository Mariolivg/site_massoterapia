<?php
// Atualiza um banco que já existia para o formato novo, sem apagar nada.
// É seguro rodar quantas vezes quiser: só cria o que ainda não existe.
// Roda sozinho quando o site precisa (veja Expediente) e também por: php scripts/atualizar-banco.php
declare(strict_types=1);

final class Migracao
{
    /** Número da versão do banco. Sobe sempre que o formato muda (veja garantir()). */
    private const VERSAO = '4';

    /** Chamada a cada pedido da API: barato (1 consulta). Atualiza o banco sozinho se estiver numa versão antiga. */
    public static function garantir(): void
    {
        try {
            $v = DB::valor("SELECT valor FROM configuracoes WHERE chave = 'esquema'");
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1146) { // 1146 = a tabela ainda não existe
                throw $e;
            }
            $v = null;
        }
        if ($v !== self::VERSAO) {
            DB::comTrava('migracao', static fn() => self::aplicar());
        }
    }

    private static function existeColuna(string $tabela, string $coluna): bool
    {
        return (int) DB::valor(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$tabela, $coluna]
        ) > 0;
    }

    /** @return string[] o que foi feito (vazio = já estava tudo em dia) */
    public static function aplicar(): array
    {
        $feito = [];

        if (!self::existeColuna('usuarios', 'observacoes')) {
            try {
                DB::exec("ALTER TABLE usuarios ADD COLUMN observacoes VARCHAR(1000) NOT NULL DEFAULT '' AFTER telefone");
                $feito[] = 'coluna usuarios.observacoes criada';
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) !== 1060) { // 1060 = alguém criou ao mesmo tempo: tudo bem
                    throw $e;
                }
            }
        }

        if (!self::existeColuna('servicos', 'imagem_id')) {
            try {
                DB::exec('ALTER TABLE servicos ADD COLUMN imagem_id INT UNSIGNED NULL AFTER ativo');
                $feito[] = 'coluna servicos.imagem_id criada';
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) !== 1060) {
                    throw $e;
                }
            }
        }

        if (!self::existeColuna('agendamentos', 'lembrete_em')) {
            try {
                DB::exec('ALTER TABLE agendamentos ADD COLUMN lembrete_em DATETIME NULL AFTER criado_em');
                $feito[] = 'coluna agendamentos.lembrete_em criada';
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) !== 1060) {
                    throw $e;
                }
            }
        }

        $tabelas = [
            'imagens' => "CREATE TABLE IF NOT EXISTS imagens (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, mime VARCHAR(30) NOT NULL,
                dados MEDIUMBLOB NOT NULL, criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'configuracoes' => "CREATE TABLE IF NOT EXISTS configuracoes (
                chave VARCHAR(50) NOT NULL PRIMARY KEY, valor TEXT NOT NULL
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'cursos' => "CREATE TABLE IF NOT EXISTS cursos (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, titulo VARCHAR(150) NOT NULL,
                detalhe VARCHAR(200) NOT NULL DEFAULT '', ordem INT NOT NULL DEFAULT 0
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        foreach ($tabelas as $nome => $sql) {
            $existia = (int) DB::valor('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$nome]) > 0;
            DB::exec($sql);
            if (!$existia) {
                $feito[] = "tabela $nome criada";
            }
        }

        DB::exec(
            "CREATE TABLE IF NOT EXISTS expediente (
               dia_semana TINYINT UNSIGNED NOT NULL PRIMARY KEY,
               ativo      TINYINT(1) NOT NULL DEFAULT 0,
               abre       CHAR(5) NOT NULL DEFAULT '08:00',
               fecha      CHAR(5) NOT NULL DEFAULT '17:00',
               pausa_ini  CHAR(5) NULL,
               pausa_fim  CHAR(5) NULL
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        if (self::semear() > 0) {
            $feito[] = 'horários de atendimento criados (segunda a sexta, ' . cfg('abre') . ' às ' . cfg('fecha') . ')';
        }
        DB::exec("REPLACE INTO configuracoes (chave, valor) VALUES ('esquema', ?)", [self::VERSAO]);
        return $feito;
    }

    /** Cria as linhas que faltam em "expediente" com os valores padrão. Devolve quantas criou. */
    public static function semear(): int
    {
        $criadas = 0;
        for ($dia = 0; $dia <= 6; $dia++) {
            $criadas += DB::exec(
                'INSERT IGNORE INTO expediente (dia_semana, ativo, abre, fecha) VALUES (?, ?, ?, ?)',
                [$dia, in_array($dia, cfg('diasAtendimento'), true) ? 1 : 0, cfg('abre'), cfg('fecha')]
            );
        }
        return $criadas;
    }
}
