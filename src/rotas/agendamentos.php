<?php
declare(strict_types=1);

function horas_ate(string $inicio): float
{
    return (Tempo::paraMin($inicio) - Tempo::paraMin(Tempo::agora())) / 60;
}

function pode_alterar(string $status, string $inicio): bool
{
    return $status === 'agendado' && horas_ate($inicio) >= cfg('antecedenciaCancelarHoras');
}

function rota_meus_agendamentos(array $m): void
{
    $u = Auth::exigirLogin();
    $linhas = DB::linhas(
        'SELECT a.id, a.inicio, a.fim, a.status, a.preco_centavos, a.duracao_min, s.nome AS servico
           FROM agendamentos a JOIN servicos s ON s.id = a.servico_id
          WHERE a.usuario_id = ? ORDER BY a.inicio DESC',
        [$u['id']]
    );
    Http::json(200, array_map(static function (array $a): array {
        $a['inicio'] = Tempo::daBanco($a['inicio']);
        $a['fim'] = Tempo::daBanco($a['fim']);
        $a['pode_alterar'] = pode_alterar($a['status'], $a['inicio']);
        return $a;
    }, $linhas));
}

function rota_criar_agendamento(array $m): void
{
    $u = Auth::exigirLogin();
    $b = Http::corpo();
    $inicio = $b['inicio'] ?? null;
    if (!Tempo::inicioValido($inicio)) {
        Http::erro(400, 'Horário inválido.');
    }
    $s = DB::linha('SELECT * FROM servicos WHERE id = ? AND ativo = 1', [Http::inteiro($b['servico_id'] ?? null) ?? 0]);
    if (!$s) {
        Http::erro(400, 'Serviço inválido.');
    }

    // Conferir + gravar juntos, com a trava: duas pessoas clicando ao mesmo tempo
    // nunca ficam com o mesmo horário.
    try {
        $r = DB::comTrava('agenda', static fn() => DB::transacao(static function () use ($u, $s, $inicio) {
            $ativos = (int) DB::valor(
                "SELECT COUNT(*) FROM agendamentos WHERE usuario_id = ? AND status = 'agendado' AND inicio >= ?",
                [$u['id'], Tempo::paraBanco(Tempo::agora())]
            );
            if ($ativos >= cfg('maxAgendamentosFuturos')) {
                return ['status' => 400, 'msg' => 'Você já tem ' . cfg('maxAgendamentosFuturos') . ' sessões marcadas. Cancele ou conclua uma para marcar outra.'];
            }
            if (!Disponibilidade::estaDisponivel($inicio, (int) $s['duracao_min'])) {
                return ['status' => 409, 'msg' => 'Esse horário não está mais disponível. Escolha outro.'];
            }
            $fim = Tempo::somarMin($inicio, (int) $s['duracao_min']);
            DB::exec(
                'INSERT INTO agendamentos (usuario_id, servico_id, inicio, fim, duracao_min, preco_centavos) VALUES (?, ?, ?, ?, ?, ?)',
                [$u['id'], $s['id'], Tempo::paraBanco($inicio), Tempo::paraBanco($fim), $s['duracao_min'], $s['preco_centavos']]
            );
            return ['id' => DB::ultimoId(), 'inicio' => $inicio, 'fim' => $fim];
        }));
    } catch (PDOException $e) {
        if (DB::ehDuplicado($e)) {
            Http::erro(409, 'Esse horário não está mais disponível. Escolha outro.');
        }
        throw $e;
    }
    if (isset($r['msg'])) {
        Http::erro($r['status'], $r['msg']);
    }
    Http::json(201, ['agendamento' => $r]);
}

function buscar_meu_agendamento(array $u, string $id): ?array
{
    return DB::linha('SELECT * FROM agendamentos WHERE id = ? AND usuario_id = ?', [(int) $id, $u['id']]);
}

function rota_cancelar_agendamento(array $m): void
{
    $u = Auth::exigirLogin();
    $ag = buscar_meu_agendamento($u, $m[1]);
    if (!$ag || $ag['status'] !== 'agendado') {
        Http::erro(404, 'Agendamento não encontrado.');
    }
    if (!pode_alterar($ag['status'], Tempo::daBanco($ag['inicio']))) {
        Http::erro(400, 'Cancelamentos só pelo site com ' . cfg('antecedenciaCancelarHoras') . 'h de antecedência. Fale com a Kemily pelo WhatsApp.');
    }
    DB::exec("UPDATE agendamentos SET status = 'cancelado' WHERE id = ?", [$ag['id']]);
    Http::json(200, ['ok' => true]);
}

function rota_remarcar_agendamento(array $m): void
{
    $u = Auth::exigirLogin();
    $b = Http::corpo();
    $inicio = $b['inicio'] ?? null;
    if (!Tempo::inicioValido($inicio)) {
        Http::erro(400, 'Horário inválido.');
    }
    $ag = buscar_meu_agendamento($u, $m[1]);
    if (!$ag || $ag['status'] !== 'agendado') {
        Http::erro(404, 'Agendamento não encontrado.');
    }
    if (!pode_alterar($ag['status'], Tempo::daBanco($ag['inicio']))) {
        Http::erro(400, 'Remarcações só pelo site com ' . cfg('antecedenciaCancelarHoras') . 'h de antecedência. Fale com a Kemily pelo WhatsApp.');
    }

    $fim = Tempo::somarMin($inicio, (int) $ag['duracao_min']);
    try {
        $ok = DB::comTrava('agenda', static function () use ($ag, $inicio, $fim): bool {
            if (!Disponibilidade::estaDisponivel($inicio, (int) $ag['duracao_min'], (int) $ag['id'])) {
                return false;
            }
            DB::exec('UPDATE agendamentos SET inicio = ?, fim = ?, lembrete_em = NULL WHERE id = ?', [Tempo::paraBanco($inicio), Tempo::paraBanco($fim), $ag['id']]);
            return true;
        });
    } catch (PDOException $e) {
        if (!DB::ehDuplicado($e)) {
            throw $e;
        }
        $ok = false;
    }
    if (!$ok) {
        Http::erro(409, 'Esse horário não está mais disponível. Escolha outro.');
    }
    Http::json(200, ['ok' => true, 'inicio' => $inicio, 'fim' => $fim]);
}
