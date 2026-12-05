<?php
declare(strict_types=1);

final class Auth
{
    private const HORAS_LEMBRAR = 24 * 7;
    private const HORAS_SEM_LEMBRAR = 12;
    // Hash de uma senha qualquer: gasta o mesmo tempo quando o e-mail não existe
    private const HASH_FALSO = '$2y$10$fmoN5D3x0s1CqwItDfgj1.LtWtcZPfTxlV6AJMepghGJLS4ncevLy';

    private static ?array $usuario = null;
    private static bool $carregado = false;

    private static function sha(string $texto): string
    {
        return hash('sha256', $texto);
    }

    public static function usuario(): ?array
    {
        if (!self::$carregado) {
            self::$carregado = true;
            $token = $_COOKIE['sid'] ?? '';
            if (is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token)) {
                $l = DB::linha(
                    'SELECT u.id, u.nome, u.email, u.telefone, u.papel
                       FROM sessoes s JOIN usuarios u ON u.id = s.usuario_id
                      WHERE s.token_hash = ? AND s.expira_em > ?',
                    [self::sha($token), Tempo::agoraUtc()]
                );
                self::$usuario = $l;
            }
        }
        return self::$usuario;
    }

    public static function exigirLogin(): array
    {
        $u = self::usuario();
        if (!$u) {
            Http::erro(401, 'Faça login para continuar.');
        }
        return $u;
    }

    public static function exigirAdmin(): array
    {
        $u = self::usuario();
        if (!$u) {
            Http::erro(401, 'Faça login para continuar.');
        }
        if ($u['papel'] !== 'admin') {
            Http::erro(403, 'Acesso restrito.');
        }
        return $u;
    }

    public static function iniciarSessao(int $usuarioId, bool $lembrar): void
    {
        $token = bin2hex(random_bytes(32));
        $horas = $lembrar ? self::HORAS_LEMBRAR : self::HORAS_SEM_LEMBRAR;
        DB::exec('DELETE FROM sessoes WHERE expira_em < ?', [Tempo::agoraUtc()]); // faxina
        DB::exec(
            'INSERT INTO sessoes (token_hash, usuario_id, expira_em) VALUES (?, ?, ?)',
            [self::sha($token), $usuarioId, gmdate('Y-m-d H:i:s', time() + $horas * 3600)]
        );
        setcookie('sid', $token, [
            'expires' => $lembrar ? time() + $horas * 3600 : 0, // 0 = some ao fechar o navegador
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => cfg('cookieSecure'),
        ]);
    }

    public static function encerrarSessao(): void
    {
        $token = $_COOKIE['sid'] ?? '';
        if (is_string($token) && $token !== '') {
            DB::exec('DELETE FROM sessoes WHERE token_hash = ?', [self::sha($token)]);
        }
        setcookie('sid', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => cfg('cookieSecure')]);
    }

    /** Encerra todas as sessões da pessoa, menos a que está sendo usada agora. */
    public static function encerrarOutrasSessoes(int $usuarioId): void
    {
        $token = $_COOKIE['sid'] ?? '';
        $atual = (is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token)) ? self::sha($token) : '';
        DB::exec('DELETE FROM sessoes WHERE usuario_id = ? AND token_hash <> ?', [$usuarioId, $atual]);
    }

    public static function conferirSenha(?array $usuario, string $senha): bool
    {
        $hash = $usuario['senha_hash'] ?? self::HASH_FALSO;
        $ok = password_verify($senha, $hash);
        return $usuario !== null && $ok;
    }

    // ---------- limite de tentativas de login ----------
    private static function chaveLogin(string $ip, string $email): string
    {
        return self::sha($ip . '|' . $email);
    }

    public static function loginBloqueado(string $ip, string $email): bool
    {
        $n = DB::valor('SELECT n FROM tentativas_login WHERE chave = ? AND reinicia_em > ?', [self::chaveLogin($ip, $email), Tempo::agoraUtc()]);
        return $n !== null && (int) $n >= 10;
    }

    public static function registrarFalha(string $ip, string $email): void
    {
        $agora = Tempo::agoraUtc();
        $nova = gmdate('Y-m-d H:i:s', time() + 15 * 60);
        DB::exec(
            'INSERT INTO tentativas_login (chave, n, reinicia_em) VALUES (?, 1, ?)
             ON DUPLICATE KEY UPDATE n = IF(reinicia_em > ?, n + 1, 1),
                                     reinicia_em = IF(reinicia_em > ?, reinicia_em, ?)',
            [self::chaveLogin($ip, $email), $nova, $agora, $agora, $nova]
        );
    }

    public static function limparFalhas(string $ip, string $email): void
    {
        DB::exec('DELETE FROM tentativas_login WHERE chave = ?', [self::chaveLogin($ip, $email)]);
    }
}
