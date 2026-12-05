<?php
declare(strict_types=1);

final class Http
{
    public static function json(int $status, $dados): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function erro(int $status, string $mensagem): never
    {
        self::json($status, ['erro' => $mensagem]);
    }

    public static function corpo(): array
    {
        $bruto = file_get_contents('php://input');
        if ($bruto === false || trim($bruto) === '') {
            return [];
        }
        if (strlen($bruto) > 10240) {
            self::erro(413, 'Dados grandes demais.');
        }
        $dados = json_decode($bruto, true);
        if (!is_array($dados)) {
            self::erro(400, 'Dados inválidos.');
        }
        return $dados;
    }

    /** Converte para inteiro só se for mesmo um número inteiro (senão null). */
    public static function inteiro($v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && floor($v) === $v) {
            return (int) $v;
        }
        if (is_string($v) && preg_match('/^-?\d{1,12}$/', $v)) {
            return (int) $v;
        }
        return null;
    }

    public static function texto($v, int $max = 1000): string
    {
        return is_string($v) ? Texto::cortar(trim($v), $max) : '';
    }
}

final class Texto
{
    public static function tamanho(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s) : (int) iconv_strlen($s);
    }

    public static function cortar(string $s, int $max): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $max) : (string) iconv_substr($s, 0, $max);
    }

    public static function minusculo(string $s): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s);
    }
}
