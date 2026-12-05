<?php
declare(strict_types=1);

final class DB
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c = cfg('db');
            $ultimo = null;
            for ($tentativa = 0; $tentativa < 15; $tentativa++) {
                try {
                    self::$pdo = new PDO(
                        "mysql:host={$c['host']};dbname={$c['nome']};charset=utf8mb4",
                        $c['usuario'],
                        $c['senha'],
                        [
                            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                            PDO::ATTR_EMULATE_PREPARES => false,
                            PDO::MYSQL_ATTR_FOUND_ROWS => true, // rowCount() = linhas encontradas, não só alteradas
                        ]
                    );
                    return self::$pdo;
                } catch (PDOException $e) {
                    $ultimo = $e;
                    sleep(1);
                }
            }
            throw $ultimo;
        }
        return self::$pdo;
    }

    public static function exec(string $sql, array $params = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }

    public static function linhas(string $sql, array $params = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    public static function linha(string $sql, array $params = []): ?array
    {
        $l = self::linhas($sql, $params);
        return $l[0] ?? null;
    }

    public static function valor(string $sql, array $params = [])
    {
        $l = self::linha($sql, $params);
        return $l === null ? null : array_values($l)[0];
    }

    public static function ultimoId(): int
    {
        return (int) self::pdo()->lastInsertId();
    }

    /** Executa $fn dentro de uma transação: se der erro, desfaz tudo. */
    public static function transacao(callable $fn)
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Só uma pessoa por vez entra aqui (trava do MySQL). Usado para "conferir horário livre
     * + gravar", de modo que duas clientes clicando juntas nunca fiquem com o mesmo horário.
     */
    public static function comTrava(string $nome, callable $fn)
    {
        if ((int) self::valor('SELECT GET_LOCK(?, 10)', [$nome]) !== 1) {
            Http::erro(503, 'O sistema está ocupado. Tente novamente em instantes.');
        }
        try {
            return $fn();
        } finally {
            self::valor('SELECT RELEASE_LOCK(?)', [$nome]);
        }
    }

    /** O erro é de "valor duplicado" (índice único)? */
    public static function ehDuplicado(Throwable $e): bool
    {
        return $e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062;
    }
}
