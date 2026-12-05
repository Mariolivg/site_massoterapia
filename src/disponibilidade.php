<?php
// O "cérebro" da agenda: descobre quais horários estão livres.
// É a ÚNICA fonte de verdade: tanto a lista que o site mostra quanto a checagem
// na hora de salvar usam esta mesma função, então nunca divergem.
declare(strict_types=1);

final class Disponibilidade
{
    /** @return string[] horários livres ("HH:MM") de um dia para uma sessão dessa duração */
    public static function listarHorarios(string $data, int $duracaoMin, int $ignorarAgendamentoId = 0): array
    {
        // Em férias não há horário nenhum (a Kemily define no painel, aba "Horários")
        if (Site::emFerias($data)) {
            return [];
        }

        // Dia e horário de atendimento vêm do que a Kemily ajustou no painel (aba "Horários")
        $dia = Expediente::doDia(Tempo::diaDaSemana($data));
        if ($dia === null) {
            return [];
        }

        $base = Tempo::paraMin($data . 'T00:00');
        $abre = $base + Tempo::horaParaMin($dia['abre']);
        $fecha = $base + Tempo::horaParaMin($dia['fecha']);
        $folga = cfg('intervaloMinutos');
        $minimo = Tempo::paraMin(Tempo::agora()) + cfg('antecedenciaMinimaAgendarHoras') * 60;

        // Sessões já marcadas, "esticadas" com a folga para os dois lados
        $ocupados = [];
        foreach (DB::linhas(
            "SELECT inicio, fim FROM agendamentos
              WHERE status = 'agendado' AND id <> ? AND inicio >= ? AND inicio <= ?",
            [$ignorarAgendamentoId, "$data 00:00:00", "$data 23:59:59"]
        ) as $a) {
            $ocupados[] = [
                'ini' => Tempo::paraMin(Tempo::daBanco($a['inicio'])) - $folga,
                'fim' => Tempo::paraMin(Tempo::daBanco($a['fim'])) + $folga,
            ];
        }

        // Folgas e bloqueios que encostam neste dia
        $bloqueios = [];
        foreach (DB::linhas(
            'SELECT inicio, fim FROM bloqueios WHERE inicio < ? AND fim > ?',
            ["$data 23:59:59", "$data 00:00:00"]
        ) as $b) {
            $bloqueios[] = [
                'ini' => Tempo::paraMin(Tempo::daBanco($b['inicio'])),
                'fim' => Tempo::paraMin(Tempo::daBanco($b['fim'])),
            ];
        }

        // A pausa (ex.: almoço) funciona como uma folga que se repete todo dia
        if ($dia['pausa_ini'] !== null) {
            $bloqueios[] = [
                'ini' => $base + Tempo::horaParaMin($dia['pausa_ini']),
                'fim' => $base + Tempo::horaParaMin($dia['pausa_fim']),
            ];
        }

        $livres = [];
        for ($inicio = $abre; $inicio + $duracaoMin <= $fecha; $inicio += cfg('passoMinutos')) {
            $fim = $inicio + $duracaoMin;
            if ($inicio < $minimo) {
                continue;
            }
            $bate = static fn(array $x): bool => $inicio < $x['fim'] && $x['ini'] < $fim;
            if (array_filter($ocupados, $bate) || array_filter($bloqueios, $bate)) {
                continue;
            }
            $livres[] = substr(Tempo::deMin($inicio), 11);
        }
        return $livres;
    }

    public static function estaDisponivel(string $inicio, int $duracaoMin, int $ignorarAgendamentoId = 0): bool
    {
        return in_array(
            substr($inicio, 11),
            self::listarHorarios(substr($inicio, 0, 10), $duracaoMin, $ignorarAgendamentoId),
            true
        );
    }
}
