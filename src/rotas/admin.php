<?php
// Área da Kemily: agenda, atendimentos, ganhos e tempo.
declare(strict_types=1);

/** Troca as datas do banco ("AAAA-MM-DD HH:MM:SS") pelo formato do site ("AAAA-MM-DDTHH:MM"). */
function fmt_datas(array $linha): array
{
    foreach (['inicio', 'fim', 'lembrete_em'] as $campo) {
        if (isset($linha[$campo])) {
            $linha[$campo] = Tempo::daBanco($linha[$campo]);
        }
    }
    return $linha;
}

const SQL_AGENDA_COLUNAS = 'a.id, a.inicio, a.fim, a.status, a.duracao_min, a.preco_centavos,
            s.nome AS servico, u.nome AS cliente, u.telefone, u.email, u.observacoes, a.lembrete_em';

// Agenda de um período (padrão: hoje em diante, 14 dias)
function rota_admin_agenda(array $m): void
{
    Auth::exigirAdmin();
    $hoje = substr(Tempo::agora(), 0, 10);
    $de = Tempo::dataValida($_GET['de'] ?? null) ? $_GET['de'] : $hoje;
    $ate = Tempo::dataValida($_GET['ate'] ?? null) ? $_GET['ate'] : substr(Tempo::deMin(Tempo::paraMin($de . 'T00:00') + 14 * 1440), 0, 10);

    $linhas = DB::linhas(
        'SELECT ' . SQL_AGENDA_COLUNAS . "
           FROM agendamentos a
           JOIN servicos s ON s.id = a.servico_id
           JOIN usuarios u ON u.id = a.usuario_id
          WHERE a.inicio >= ? AND a.inicio <= ? AND a.status <> 'cancelado'
          ORDER BY a.inicio",
        ["$de 00:00:00", "$ate 23:59:59"]
    );
    // Atendimentos que já passaram e ainda não foram marcados como realizados
    $pendentes = DB::linhas(
        'SELECT ' . SQL_AGENDA_COLUNAS . "
           FROM agendamentos a
           JOIN servicos s ON s.id = a.servico_id
           JOIN usuarios u ON u.id = a.usuario_id
          WHERE a.status = 'agendado' AND a.inicio < ? ORDER BY a.inicio",
        [Tempo::paraBanco(Tempo::agora())]
    );
    Http::json(200, [
        'de' => $de,
        'ate' => $ate,
        'agendamentos' => array_map('fmt_datas', $linhas),
        'pendentes' => array_map('fmt_datas', $pendentes),
    ]);
}

// Marcar atendimento como realizado (é isso que conta como ganho)
function rota_admin_concluir(array $m): void
{
    Auth::exigirAdmin();
    $ag = DB::linha('SELECT * FROM agendamentos WHERE id = ?', [(int) $m[1]]);
    if (!$ag || $ag['status'] !== 'agendado') {
        Http::erro(404, 'Agendamento não encontrado.');
    }
    if (Tempo::daBanco($ag['inicio']) > Tempo::agora()) {
        Http::erro(400, 'Esse atendimento ainda não começou.');
    }
    DB::exec("UPDATE agendamentos SET status = 'concluido' WHERE id = ?", [$ag['id']]);
    Http::json(200, ['ok' => true]);
}

// A Kemily pode cancelar a qualquer momento (sem a regra das 24h)
function rota_admin_cancelar(array $m): void
{
    Auth::exigirAdmin();
    $ag = DB::linha('SELECT * FROM agendamentos WHERE id = ?', [(int) $m[1]]);
    if (!$ag || $ag['status'] !== 'agendado') {
        Http::erro(404, 'Agendamento não encontrado.');
    }
    DB::exec("UPDATE agendamentos SET status = 'cancelado' WHERE id = ?", [$ag['id']]);
    Http::json(200, ['ok' => true]);
}

// ---------- Flexibilidade: a Kemily marca/remarca em qualquer horário ----------
// Regra única: duas sessões nunca podem se sobrepor. O intervalo de 15 min vira só um AVISO.
function admin_conflitos(string $inicio, string $fim, int $ignorarId = 0): array
{
    $folga = cfg('intervaloMinutos');
    $ini = Tempo::paraMin($inicio);
    $f = Tempo::paraMin($fim);
    $vizinhos = DB::linhas(
        "SELECT a.id, a.inicio, a.fim, u.nome AS cliente FROM agendamentos a JOIN usuarios u ON u.id = a.usuario_id
          WHERE a.status = 'agendado' AND a.id <> ? AND a.inicio < ? AND a.fim > ?",
        [$ignorarId, Tempo::paraBanco(Tempo::deMin($f + $folga)), Tempo::paraBanco(Tempo::deMin($ini - $folga))]
    );
    $sobrepoe = [];
    $colado = [];
    foreach (array_map('fmt_datas', $vizinhos) as $v) {
        if (Tempo::paraMin($v['inicio']) < $f && $ini < Tempo::paraMin($v['fim'])) {
            $sobrepoe[] = $v;
        } else {
            $colado[] = $v;
        }
    }
    return ['sobrepoe' => $sobrepoe, 'colado' => $colado];
}

function admin_avisos(string $inicio, string $fim): array
{
    $avisos = Expediente::avisos($inicio, $fim); // fora do expediente ou dentro da pausa
    if (Site::emFerias(substr($inicio, 0, 10))) {
        $avisos[] = 'Esse dia está dentro das suas férias.';
    }
    $bloq = DB::linha('SELECT motivo FROM bloqueios WHERE inicio < ? AND fim > ? LIMIT 1', [Tempo::paraBanco($fim), Tempo::paraBanco($inicio)]);
    if ($bloq) {
        $avisos[] = 'Esse horário está dentro de uma folga' . ($bloq['motivo'] !== '' ? " ({$bloq['motivo']})" : '') . '.';
    }
    return $avisos;
}

function admin_msg_choque(array $v): string
{
    return "Choca com a sessão de {$v['cliente']} (" . substr($v['inicio'], 11) . '–' . substr($v['fim'], 11) . ').';
}

// Lista de clientes (aba "Clientes" e escolha de cliente ao marcar um encaixe)
function rota_admin_clientes(array $m): void
{
    Auth::exigirAdmin();
    $q = '%' . str_replace(['%', '_'], '', trim((string) ($_GET['q'] ?? ''))) . '%';
    $linhas = DB::linhas(
        "SELECT u.id, u.nome, u.telefone, u.email, u.observacoes,
                (SELECT COUNT(*) FROM agendamentos a WHERE a.usuario_id = u.id AND a.status = 'concluido') AS sessoes,
                (SELECT MIN(a.inicio) FROM agendamentos a WHERE a.usuario_id = u.id AND a.status = 'agendado' AND a.inicio >= ?) AS proxima
           FROM usuarios u
          WHERE u.papel = 'cliente' AND (u.nome LIKE ? OR u.telefone LIKE ? OR u.email LIKE ?)
          ORDER BY u.nome LIMIT 100",
        [Tempo::paraBanco(Tempo::agora()), $q, $q, $q]
    );
    Http::json(200, array_map(static function (array $c): array {
        $temConta = !str_ends_with($c['email'], '@sem-conta.invalid');
        return [
            'id' => (int) $c['id'],
            'nome' => $c['nome'],
            'telefone' => $c['telefone'],
            'email' => $temConta ? $c['email'] : '',
            'observacoes' => $c['observacoes'],
            'tem_conta' => $temConta,
            'sessoes' => (int) $c['sessoes'],
            'proxima' => $c['proxima'] !== null ? Tempo::daBanco($c['proxima']) : null,
        ];
    }, $linhas));
}

// Cliente esqueceu a senha: a Kemily gera uma senha temporária e passa pelo WhatsApp
function rota_admin_redefinir_senha(array $m): void
{
    Auth::exigirAdmin();
    $c = DB::linha("SELECT id, email FROM usuarios WHERE id = ? AND papel = 'cliente'", [(int) $m[1]]);
    if (!$c) {
        Http::erro(404, 'Cliente não encontrada.');
    }
    if (str_ends_with($c['email'], '@sem-conta.invalid')) {
        Http::erro(400, 'Essa cliente não tem conta no site, então não tem senha.');
    }
    $alfabeto = 'abcdefghjkmnpqrstuvwxyz23456789'; // sem letras parecidas (l, i, o, 0, 1)
    $senha = '';
    for ($i = 0; $i < 10; $i++) {
        $senha .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    }
    DB::exec('UPDATE usuarios SET senha_hash = ? WHERE id = ?', [password_hash($senha, PASSWORD_BCRYPT), $c['id']]);
    DB::exec('DELETE FROM sessoes WHERE usuario_id = ?', [$c['id']]); // desconecta quem estiver logada
    Http::json(200, ['senha_temporaria' => $senha]);
}

// Marcar para uma cliente (ex.: ela pediu pelo WhatsApp), em qualquer dia e horário
function rota_admin_criar_agendamento(array $m): void
{
    Auth::exigirAdmin();
    $b = Http::corpo();
    $inicio = $b['inicio'] ?? null;
    if (!Tempo::inicioValido($inicio)) {
        Http::erro(400, 'Horário inválido.');
    }
    $s = DB::linha('SELECT * FROM servicos WHERE id = ?', [Http::inteiro($b['servico_id'] ?? null) ?? 0]);
    if (!$s) {
        Http::erro(400, 'Serviço inválido.');
    }

    $preco = (int) $s['preco_centavos'];
    $enviado = $b['preco_centavos'] ?? null;
    if ($enviado !== null && $enviado !== '') {
        $preco = Http::inteiro($enviado);
        if ($preco === null || $preco < 0) {
            Http::erro(400, 'Valor inválido.');
        }
    }

    $clienteId = Http::inteiro($b['cliente_id'] ?? null) ?? 0;
    $nome = Http::texto($b['cliente_nome'] ?? '', 100);
    $fone = preg_replace('/\D/', '', is_string($b['cliente_telefone'] ?? null) ? $b['cliente_telefone'] : '');
    $fim = Tempo::somarMin($inicio, (int) $s['duracao_min']);

    try {
        $r = DB::comTrava('agenda', static fn() => DB::transacao(static function () use ($s, $inicio, $fim, $preco, $clienteId, $nome, $fone) {
            $usuarioId = $clienteId;
            if ($usuarioId) {
                if (!DB::linha("SELECT 1 FROM usuarios WHERE id = ? AND papel = 'cliente'", [$usuarioId])) {
                    return ['status' => 400, 'msg' => 'Cliente não encontrada.'];
                }
            } else {
                if (Texto::tamanho($nome) < 2) {
                    return ['status' => 400, 'msg' => 'Informe o nome da cliente.'];
                }
                if ($fone !== '' && (strlen($fone) < 10 || strlen($fone) > 11)) {
                    return ['status' => 400, 'msg' => 'Telefone inválido. Use DDD + número.'];
                }
                // Cliente sem conta no site: não consegue entrar (senha_hash inválido de propósito)
                DB::exec(
                    "INSERT INTO usuarios (nome, email, telefone, senha_hash) VALUES (?, ?, ?, '!')",
                    [$nome, 'sem-conta-' . bin2hex(random_bytes(8)) . '@sem-conta.invalid', $fone]
                );
                $usuarioId = DB::ultimoId();
            }
            $c = admin_conflitos($inicio, $fim);
            if ($c['sobrepoe']) {
                throw new RuntimeException('choque:' . admin_msg_choque($c['sobrepoe'][0])); // desfaz a criação da cliente
            }
            DB::exec(
                'INSERT INTO agendamentos (usuario_id, servico_id, inicio, fim, duracao_min, preco_centavos) VALUES (?, ?, ?, ?, ?, ?)',
                [$usuarioId, $s['id'], Tempo::paraBanco($inicio), Tempo::paraBanco($fim), $s['duracao_min'], $preco]
            );
            $id = DB::ultimoId();
            $avisos = admin_avisos($inicio, $fim);
            if ($c['colado']) {
                $avisos[] = 'Fica a menos de ' . cfg('intervaloMinutos') . ' min de outra sessão (sem tempo para arrumar a sala).';
            }
            return ['id' => $id, 'inicio' => $inicio, 'fim' => $fim, 'avisos' => $avisos];
        }));
    } catch (RuntimeException $e) {
        if (str_starts_with($e->getMessage(), 'choque:')) {
            Http::erro(409, substr($e->getMessage(), 7));
        }
        throw $e;
    } catch (PDOException $e) {
        if (DB::ehDuplicado($e)) {
            Http::erro(409, 'Já existe uma sessão nesse horário.');
        }
        throw $e;
    }
    if (isset($r['msg'])) {
        Http::erro($r['status'], $r['msg']);
    }
    Http::json(201, ['agendamento' => $r]);
}

// Remarcar qualquer sessão para qualquer horário
function rota_admin_remarcar(array $m): void
{
    Auth::exigirAdmin();
    $b = Http::corpo();
    $inicio = $b['inicio'] ?? null;
    if (!Tempo::inicioValido($inicio)) {
        Http::erro(400, 'Horário inválido.');
    }
    $ag = DB::linha('SELECT * FROM agendamentos WHERE id = ?', [(int) $m[1]]);
    if (!$ag || $ag['status'] !== 'agendado') {
        Http::erro(404, 'Agendamento não encontrado.');
    }
    $fim = Tempo::somarMin($inicio, (int) $ag['duracao_min']);

    try {
        $r = DB::comTrava('agenda', static function () use ($ag, $inicio, $fim) {
            $c = admin_conflitos($inicio, $fim, (int) $ag['id']);
            if ($c['sobrepoe']) {
                return ['status' => 409, 'msg' => admin_msg_choque($c['sobrepoe'][0])];
            }
            DB::exec('UPDATE agendamentos SET inicio = ?, fim = ?, lembrete_em = NULL WHERE id = ?', [Tempo::paraBanco($inicio), Tempo::paraBanco($fim), $ag['id']]);
            $avisos = admin_avisos($inicio, $fim);
            if ($c['colado']) {
                $avisos[] = 'Fica a menos de ' . cfg('intervaloMinutos') . ' min de outra sessão (sem tempo para arrumar a sala).';
            }
            return ['ok' => true, 'inicio' => $inicio, 'fim' => $fim, 'avisos' => $avisos];
        });
    } catch (PDOException $e) {
        if (DB::ehDuplicado($e)) {
            Http::erro(409, 'Já existe uma sessão nesse horário.');
        }
        throw $e;
    }
    if (isset($r['msg'])) {
        Http::erro($r['status'], $r['msg']);
    }
    Http::json(200, $r);
}

// Ganhos e tempo de um mês (?mes=AAAA-MM)
function rota_admin_resumo(array $m): void
{
    Auth::exigirAdmin();
    $mes = (is_string($_GET['mes'] ?? null) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $_GET['mes'])) ? $_GET['mes'] : substr(Tempo::agora(), 0, 7);
    $q = static function (string $status) use ($mes): array {
        $l = DB::linha(
            "SELECT COUNT(*) AS atendimentos, COALESCE(SUM(preco_centavos), 0) AS centavos, COALESCE(SUM(duracao_min), 0) AS minutos
               FROM agendamentos WHERE status = ? AND DATE_FORMAT(inicio, '%Y-%m') = ?",
            [$status, $mes]
        );
        return ['atendimentos' => (int) $l['atendimentos'], 'centavos' => (int) $l['centavos'], 'minutos' => (int) $l['minutos']];
    };
    $concluidos = $q('concluido');
    $agendados = $q('agendado');
    $cancelados = (int) DB::valor("SELECT COUNT(*) FROM agendamentos WHERE status = 'cancelado' AND DATE_FORMAT(inicio, '%Y-%m') = ?", [$mes]);
    $porServico = array_map(static fn(array $l): array => [
        'servico' => $l['servico'],
        'atendimentos' => (int) $l['atendimentos'],
        'centavos' => (int) $l['centavos'],
    ], DB::linhas(
        "SELECT s.nome AS servico, COUNT(*) AS atendimentos, SUM(a.preco_centavos) AS centavos
           FROM agendamentos a JOIN servicos s ON s.id = a.servico_id
          WHERE a.status = 'concluido' AND DATE_FORMAT(a.inicio, '%Y-%m') = ?
          GROUP BY s.id, s.nome ORDER BY centavos DESC",
        [$mes]
    ));
    Http::json(200, [
        'mes' => $mes,
        'recebido_centavos' => $concluidos['centavos'],
        'atendimentos_concluidos' => $concluidos['atendimentos'],
        'minutos_trabalhados' => $concluidos['minutos'],
        'previsto_centavos' => $agendados['centavos'],
        'atendimentos_agendados' => $agendados['atendimentos'],
        'cancelados' => $cancelados,
        'por_servico' => $porServico,
    ]);
}

// ---------- Folgas, férias, compromissos pessoais ----------
function rota_admin_listar_bloqueios(array $m): void
{
    Auth::exigirAdmin();
    Http::json(200, array_map('fmt_datas', DB::linhas(
        'SELECT id, inicio, fim, motivo FROM bloqueios WHERE fim >= ? ORDER BY inicio',
        [Tempo::paraBanco(Tempo::agora())]
    )));
}

function rota_admin_criar_bloqueio(array $m): void
{
    Auth::exigirAdmin();
    $b = Http::corpo();
    $inicio = $b['inicio'] ?? null;
    $fim = $b['fim'] ?? null;
    if (!Tempo::inicioValido($inicio) || !Tempo::inicioValido($fim) || $fim <= $inicio) {
        Http::erro(400, 'Período inválido.');
    }
    DB::exec(
        'INSERT INTO bloqueios (inicio, fim, motivo) VALUES (?, ?, ?)',
        [Tempo::paraBanco($inicio), Tempo::paraBanco($fim), Http::texto($b['motivo'] ?? '', 200)]
    );
    $id = DB::ultimoId();
    // Avisa se já existem clientes marcadas dentro do período bloqueado
    $conflitos = DB::linhas(
        "SELECT a.id, a.inicio, u.nome AS cliente, u.telefone FROM agendamentos a JOIN usuarios u ON u.id = a.usuario_id
          WHERE a.status = 'agendado' AND a.inicio < ? AND a.fim > ? ORDER BY a.inicio",
        [Tempo::paraBanco($fim), Tempo::paraBanco($inicio)]
    );
    Http::json(201, ['id' => $id, 'conflitos' => array_map('fmt_datas', $conflitos)]);
}

function rota_admin_remover_bloqueio(array $m): void
{
    Auth::exigirAdmin();
    DB::exec('DELETE FROM bloqueios WHERE id = ?', [(int) $m[1]]);
    Http::json(200, ['ok' => true]);
}

// ---------- Serviços: preço, duração, ativar/desativar ----------
function rota_admin_listar_servicos(array $m): void
{
    Auth::exigirAdmin();
    Http::json(200, DB::linhas('SELECT id, nome, descricao, duracao_min, preco_centavos, ativo, imagem_id FROM servicos ORDER BY id'));
}

function admin_ler_servico(array $b): ?array
{
    $nome = Http::texto($b['nome'] ?? '', 100);
    $duracao = Http::inteiro($b['duracao_min'] ?? null);
    $preco = Http::inteiro($b['preco_centavos'] ?? null);
    if ($nome === '' || $duracao === null || $duracao < 10 || $duracao > 480) {
        return null;
    }
    if ($preco === null || $preco < 0 || $preco > 100000000) {
        return null;
    }
    return [
        'nome' => $nome,
        'descricao' => Http::texto($b['descricao'] ?? '', 500),
        'duracao' => $duracao,
        'preco' => $preco,
        'ativo' => ($b['ativo'] ?? true) === false ? 0 : 1,
    ];
}

function rota_admin_criar_servico(array $m): void
{
    Auth::exigirAdmin();
    $s = admin_ler_servico(Http::corpo());
    if (!$s) {
        Http::erro(400, 'Dados do serviço inválidos.');
    }
    DB::exec(
        'INSERT INTO servicos (nome, descricao, duracao_min, preco_centavos, ativo) VALUES (?, ?, ?, ?, ?)',
        [$s['nome'], $s['descricao'], $s['duracao'], $s['preco'], $s['ativo']]
    );
    Http::json(201, ['id' => DB::ultimoId()]);
}

function rota_admin_atualizar_servico(array $m): void
{
    Auth::exigirAdmin();
    $s = admin_ler_servico(Http::corpo());
    if (!$s) {
        Http::erro(400, 'Dados do serviço inválidos.');
    }
    $n = DB::exec(
        'UPDATE servicos SET nome = ?, descricao = ?, duracao_min = ?, preco_centavos = ?, ativo = ? WHERE id = ?',
        [$s['nome'], $s['descricao'], $s['duracao'], $s['preco'], $s['ativo'], (int) $m[1]]
    );
    if ($n === 0) {
        Http::erro(404, 'Serviço não encontrado.');
    }
    Http::json(200, ['ok' => true]);
}

// ---------- Dias e horários de atendimento ----------
function rota_admin_ver_expediente(array $m): void
{
    Auth::exigirAdmin();
    Http::json(200, ['dias' => array_values(Expediente::todos())]);
}

function rota_admin_salvar_expediente(array $m): void
{
    Auth::exigirAdmin();
    [$linhas, $erro] = Expediente::validar(Http::corpo()['dias'] ?? null);
    if ($erro !== null) {
        Http::erro(400, $erro);
    }
    $antes = Expediente::todos();
    Expediente::salvar($linhas);

    // Avisa quem já estava marcada e deixou de caber nos novos horários (sessões que cabiam antes e agora não)
    $afetadas = [];
    $futuras = DB::linhas(
        "SELECT a.id, a.inicio, a.fim, s.nome AS servico, u.nome AS cliente, u.telefone
           FROM agendamentos a
           JOIN servicos s ON s.id = a.servico_id
           JOIN usuarios u ON u.id = a.usuario_id
          WHERE a.status = 'agendado' AND a.inicio >= ? ORDER BY a.inicio LIMIT 1000",
        [Tempo::paraBanco(Tempo::agora())]
    );
    foreach (array_map('fmt_datas', $futuras) as $a) {
        if (!Expediente::avisos($a['inicio'], $a['fim'], $antes) && Expediente::avisos($a['inicio'], $a['fim'], $linhas)) {
            $afetadas[] = $a;
        }
    }
    Http::json(200, ['dias' => array_values($linhas), 'conflitos' => array_slice($afetadas, 0, 50)]);
}

// ---------- Lembretes pelo WhatsApp ----------
// Sessões dos próximos dias que ainda não receberam lembrete (a lista de "a fazer" da Kemily)
function rota_admin_lembretes(array $m): void
{
    Auth::exigirAdmin();
    $agora = Tempo::agora();
    $ate = substr(Tempo::deMin(Tempo::paraMin(substr($agora, 0, 10) . 'T00:00') + 3 * 1440), 0, 10);
    $linhas = DB::linhas(
        'SELECT ' . SQL_AGENDA_COLUNAS . "
           FROM agendamentos a
           JOIN servicos s ON s.id = a.servico_id
           JOIN usuarios u ON u.id = a.usuario_id
          WHERE a.status = 'agendado' AND a.inicio >= ? AND a.inicio <= ?
            AND a.lembrete_em IS NULL AND LENGTH(u.telefone) IN (10, 11)
          ORDER BY a.inicio",
        [Tempo::paraBanco($agora), "$ate 23:59:59"]
    );
    Http::json(200, ['lembretes' => array_map('fmt_datas', $linhas)]);
}

// A Kemily abriu o WhatsApp com o lembrete: guarda que já foi enviado
function rota_admin_marcar_lembrete(array $m): void
{
    Auth::exigirAdmin();
    $ag = DB::linha('SELECT id, status FROM agendamentos WHERE id = ?', [(int) $m[1]]);
    if (!$ag || $ag['status'] !== 'agendado') {
        Http::erro(404, 'Agendamento não encontrado.');
    }
    $quando = Tempo::agora();
    DB::exec('UPDATE agendamentos SET lembrete_em = ? WHERE id = ?', [Tempo::paraBanco($quando), $ag['id']]);
    Http::json(200, ['ok' => true, 'lembrete_em' => $quando]);
}
