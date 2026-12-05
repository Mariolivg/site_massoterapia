<?php
// Dias e horários de atendimento (a Kemily ajusta no painel, aba "Horários").
// É a ÚNICA fonte de verdade: a agenda do site, os avisos do painel e a validação usam esta classe.
declare(strict_types=1);

final class Expediente
{
    public const NOMES = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
    private const HORA = '/^([01]\d|2[0-3]):[0-5]\d$/';

    private static ?array $cache = null;

    private static function ler(): array
    {
        return DB::linhas('SELECT dia_semana, ativo, abre, fecha, pausa_ini, pausa_fim FROM expediente ORDER BY dia_semana');
    }

    /** @return array<int, array> os 7 dias, indexados por dia da semana (0 = domingo) */
    public static function todos(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        try {
            $linhas = self::ler();
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1146) { // 1146 = tabela ainda não existe (banco da versão antiga)
                throw $e;
            }
            DB::comTrava('migracao', static fn() => Migracao::aplicar());
            $linhas = self::ler();
        }
        if (count($linhas) < 7) { // banco novo: preenche com o padrão na primeira vez
            DB::comTrava('migracao', static fn() => Migracao::semear());
            $linhas = self::ler();
        }
        $dias = [];
        foreach ($linhas as $l) {
            $dias[(int) $l['dia_semana']] = [
                'dia' => (int) $l['dia_semana'],
                'ativo' => (bool) $l['ativo'],
                'abre' => $l['abre'],
                'fecha' => $l['fecha'],
                'pausa_ini' => $l['pausa_ini'],
                'pausa_fim' => $l['pausa_fim'],
            ];
        }
        return self::$cache = $dias;
    }

    /** O expediente do dia da semana, ou null se ela não atende nesse dia. */
    public static function doDia(int $diaSemana): ?array
    {
        $d = self::todos()[$diaSemana] ?? null;
        return ($d && $d['ativo']) ? $d : null;
    }

    /** @return int[] dias da semana em que atende */
    public static function diasAtivos(): array
    {
        return array_values(array_map(
            static fn(array $d): int => $d['dia'],
            array_filter(self::todos(), static fn(array $d): bool => $d['ativo'])
        ));
    }

    /**
     * Confere se uma sessão cabe no expediente. Devolve os avisos (vazio = cabe direitinho).
     * $tabela permite comparar com o expediente antigo (usado ao salvar mudanças).
     */
    public static function avisos(string $inicio, string $fim, ?array $tabela = null): array
    {
        $tabela ??= self::todos();
        $base = substr($inicio, 0, 10);
        $d = $tabela[Tempo::diaDaSemana($base)] ?? null;
        $hi = substr($inicio, 11);
        $hf = substr($fim, 11);
        if (!$d || !$d['ativo'] || substr($fim, 0, 10) !== $base || $hi < $d['abre'] || $hf > $d['fecha']) {
            return ['Esse horário está fora do expediente normal.'];
        }
        if ($d['pausa_ini'] !== null && $hi < $d['pausa_fim'] && $d['pausa_ini'] < $hf) {
            return ["Esse horário cai na pausa ({$d['pausa_ini']}–{$d['pausa_fim']})."];
        }
        return [];
    }

    private static function horaOk($h): bool
    {
        return is_string($h) && preg_match(self::HORA, $h) === 1;
    }

    /** @return array{0: ?array, 1: ?string} [linhas prontas para salvar, mensagem de erro] */
    public static function validar($dias): array
    {
        if (!is_array($dias) || count($dias) !== 7) {
            return [null, 'Envie os 7 dias da semana.'];
        }
        $vistos = [];
        $saida = [];
        foreach ($dias as $d) {
            if (!is_array($d)) {
                return [null, 'Dados inválidos.'];
            }
            $n = Http::inteiro($d['dia'] ?? null);
            if ($n === null || $n < 0 || $n > 6 || isset($vistos[$n])) {
                return [null, 'Dia da semana inválido.'];
            }
            $vistos[$n] = true;
            $nome = self::NOMES[$n];
            $ativo = ($d['ativo'] ?? false) === true;
            $abre = $d['abre'] ?? '';
            $fecha = $d['fecha'] ?? '';
            $pi = ($d['pausa_ini'] ?? '') === '' ? null : ($d['pausa_ini'] ?? null);
            $pf = ($d['pausa_fim'] ?? '') === '' ? null : ($d['pausa_fim'] ?? null);

            if ($ativo) {
                if (!self::horaOk($abre) || !self::horaOk($fecha)) {
                    return [null, "Horário inválido em $nome."];
                }
                if ($abre >= $fecha) {
                    return [null, "Em $nome, a hora de começar precisa ser antes da hora de terminar."];
                }
                if ($pi !== null || $pf !== null) {
                    if (!self::horaOk($pi) || !self::horaOk($pf) || $pi >= $pf || $pi < $abre || $pf > $fecha) {
                        return [null, "A pausa de $nome precisa estar completa (de/até) e dentro do horário de atendimento."];
                    }
                }
            } else {
                // Dia sem atendimento: guarda os horários só se estiverem certos (para reaparecerem quando ela reativar)
                if (!self::horaOk($abre) || !self::horaOk($fecha) || $abre >= $fecha) {
                    [$abre, $fecha] = ['08:00', '17:00'];
                }
                if (!self::horaOk($pi) || !self::horaOk($pf) || $pi >= $pf || $pi < $abre || $pf > $fecha) {
                    $pi = $pf = null;
                }
            }
            $saida[$n] = ['dia' => $n, 'ativo' => $ativo, 'abre' => $abre, 'fecha' => $fecha, 'pausa_ini' => $pi, 'pausa_fim' => $pf];
        }
        ksort($saida);
        return [$saida, null];
    }

    public static function salvar(array $linhas): void
    {
        DB::transacao(static function () use ($linhas): void {
            foreach ($linhas as $l) {
                DB::exec(
                    'REPLACE INTO expediente (dia_semana, ativo, abre, fecha, pausa_ini, pausa_fim) VALUES (?, ?, ?, ?, ?, ?)',
                    [$l['dia'], $l['ativo'] ? 1 : 0, $l['abre'], $l['fecha'], $l['pausa_ini'], $l['pausa_fim']]
                );
            }
        });
        self::$cache = null;
    }
}
