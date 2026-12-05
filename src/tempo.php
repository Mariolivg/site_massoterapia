<?php
// Datas e horas trafegam como texto "AAAA-MM-DDTHH:MM" no horário de Brasília.
// No banco ficam como DATETIME ("AAAA-MM-DD HH:MM:SS"), sem conversão de fuso:
// o que está no banco é o que a cliente vê.
declare(strict_types=1);

final class Tempo
{
    /** Hora atual em Brasília. Nos testes automáticos o relógio pode ser "de mentira". */
    public static function agora(): string
    {
        $arquivo = getenv('RELOGIO_ARQUIVO');
        if ($arquivo && is_file($arquivo)) {
            $v = trim((string) file_get_contents($arquivo));
            if (self::inicioValido($v)) {
                return $v;
            }
        }
        return (new DateTimeImmutable('now', new DateTimeZone(cfg('fusoHorario'))))->format('Y-m-d\TH:i');
    }

    /** "AAAA-MM-DDTHH:MM" -> minutos corridos (só para fazer contas) */
    public static function paraMin(string $texto): int
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $texto, new DateTimeZone('UTC'));
        return intdiv($d->getTimestamp(), 60);
    }

    public static function deMin(int $min): string
    {
        return gmdate('Y-m-d\TH:i', $min * 60);
    }

    public static function somarMin(string $texto, int $n): string
    {
        return self::deMin(self::paraMin($texto) + $n);
    }

    public static function horaParaMin(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return $h * 60 + $m;
    }

    public static function dataValida($d): bool
    {
        return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1
            && substr(self::deMinSeguro($d . 'T00:00'), 0, 10) === $d;
    }

    public static function inicioValido($s): bool
    {
        return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $s) === 1
            && self::deMinSeguro($s) === $s;
    }

    private static function deMinSeguro(string $s): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $s, new DateTimeZone('UTC'));
        return $d ? $d->format('Y-m-d\TH:i') : '';
    }

    public static function diaDaSemana(string $data): int
    {
        return (int) gmdate('w', self::paraMin($data . 'T00:00') * 60);
    }

    /** "2026-11-09T09:00" -> "2026-11-09 09:00:00" (formato do MySQL) */
    public static function paraBanco(string $texto): string
    {
        return str_replace('T', ' ', $texto) . ':00';
    }

    /** "2026-11-09 09:00:00" -> "2026-11-09T09:00" */
    public static function daBanco(string $texto): string
    {
        return str_replace(' ', 'T', substr($texto, 0, 16));
    }

    /** Hora atual em UTC no formato do MySQL (usada em sessões e limite de login) */
    public static function agoraUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
