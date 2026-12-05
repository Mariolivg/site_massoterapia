<?php
// Testes automáticos da agenda. Rodar com: docker compose exec app php tests/teste.php
// Usa um banco separado (site_massoterapia_teste) e um relógio de mentira:
// não mexe nos dados reais.
declare(strict_types=1);

$raiz = dirname(__DIR__);
$host = getenv('DB_HOST') ?: 'banco';
$usuario = getenv('DB_USER') ?: 'app';
$senhaDb = getenv('DB_SENHA') !== false ? getenv('DB_SENHA') : 'trocar-esta-senha';
$bancoTeste = getenv('DB_NAME_TESTE') ?: ((getenv('DB_NAME') ?: 'site_massoterapia') . '_teste');
$porta = 8099;
$relogioArquivo = sys_get_temp_dir() . '/relogio-teste-' . getmypid() . '.txt';

// ---------- banco de teste limpo ----------
$pdo = new PDO("mysql:host=$host;dbname=$bancoTeste;charset=utf8mb4", $usuario, $senhaDb, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $pdo->exec("DROP TABLE `$t`");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec((string) file_get_contents($raiz . '/sql/01-schema.sql'));

// ---------- servidor de teste ----------
function definirRelogio(string $quando): void
{
    global $relogioArquivo;
    file_put_contents($relogioArquivo, $quando);
}
definirRelogio('2026-11-06T10:00'); // "hoje" é sexta-feira, 6 de novembro de 2026, 10:00

$pub = is_dir("$raiz/html") ? "$raiz/html" : "$raiz/public";
$env = array_merge(getenv(), [
    'DB_NAME' => $bancoTeste,
    'RELOGIO_ARQUIVO' => $relogioArquivo,
    'PHP_CLI_SERVER_WORKERS' => '8', // vários atendimentos ao mesmo tempo, como o Apache
]);
$proc = proc_open(
    ['php', '-S', "127.0.0.1:$porta", '-t', $pub, "$raiz/tests/roteador-teste.php"],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', sys_get_temp_dir() . '/teste-servidor.log', 'w']],
    $pipes,
    $raiz,
    $env
);
register_shutdown_function(static function () use ($proc, $relogioArquivo): void {
    if (is_resource($proc)) {
        proc_terminate($proc);
    }
    @unlink($relogioArquivo);
});

$base = "http://127.0.0.1:$porta";
for ($i = 0; $i < 50; $i++) {
    $ch = curl_init("$base/api/config");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_exec($ch);
    $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
    curl_close($ch);
    if ($ok) {
        break;
    }
    usleep(100000);
}
if (!$ok) {
    fwrite(STDERR, "Não consegui iniciar o servidor de teste. Veja " . sys_get_temp_dir() . "/teste-servidor.log\n");
    exit(1);
}

// ---------- ferramentas de teste ----------
$passou = 0;
$falhou = 0;
function confere(string $descricao, bool $condicao, string $detalhe = ''): void
{
    global $passou, $falhou;
    if ($condicao) {
        $passou++;
        echo "  ok   $descricao\n";
    } else {
        $falhou++;
        echo "  FALHOU $descricao $detalhe\n";
    }
}

class Cliente
{
    public string $cookie = '';

    public function __construct(private string $base) {}

    private function preparar(string $metodo, string $rota, $corpo)
    {
        $ch = curl_init($this->base . $rota);
        $cabecalhos = ['Content-Type: application/json'];
        if ($this->cookie !== '') {
            $cabecalhos[] = 'Cookie: ' . $this->cookie;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_HTTPHEADER => $cabecalhos,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => function ($c, string $linha): int {
                if (stripos($linha, 'Set-Cookie:') === 0 && preg_match('/Set-Cookie:\s*(sid=[^;]*)/i', $linha, $m)) {
                    $this->cookie = $m[1] === 'sid=' || $m[1] === 'sid=deleted' ? '' : $m[1];
                }
                return strlen($linha);
            },
        ]);
        if ($corpo !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpo));
        }
        return $ch;
    }

    public function chamar(string $metodo, string $rota, $corpo = null): array
    {
        $ch = $this->preparar($metodo, $rota, $corpo);
        $texto = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $dados = json_decode((string) $texto, true);
        return ['status' => $status, 'dados' => is_array($dados) ? $dados : []];
    }

    /** Pedido com corpo "cru" (ex.: uma imagem) e/ou cabeçalhos extras; devolve também o corpo e os cabeçalhos da resposta. */
    public function bruto(string $metodo, string $rota, ?string $corpo = null, string $tipo = 'application/octet-stream', array $extra = []): array
    {
        $ch = curl_init($this->base . $rota);
        $cab = array_merge(["Content-Type: $tipo"], $extra);
        if ($this->cookie !== '') {
            $cab[] = 'Cookie: ' . $this->cookie;
        }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $cab, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
        if ($corpo !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $corpo);
        }
        $resp = (string) curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $tam = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $texto = substr($resp, $tam);
        $dados = json_decode($texto, true);
        return ['status' => $status, 'corpo' => $texto, 'cabecalhos' => substr($resp, 0, $tam), 'dados' => is_array($dados) ? $dados : []];
    }

    public function get(string $rota): array { return $this->chamar('GET', $rota); }
    public function post(string $rota, array $corpo = []): array { return $this->chamar('POST', $rota, (object) $corpo); }

    /** Várias requisições ao mesmo tempo (para testar quem clica junto) */
    public static function paralelo(array $pedidos): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($pedidos as $i => [$cliente, $metodo, $rota, $corpo]) {
            $handles[$i] = $cliente->preparar($metodo, $rota, (object) $corpo);
            curl_multi_add_handle($multi, $handles[$i]);
        }
        do {
            curl_multi_exec($multi, $ativos);
            curl_multi_select($multi, 0.2);
        } while ($ativos > 0);
        $status = [];
        foreach ($handles as $i => $ch) {
            $status[$i] = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
        return $status;
    }
}

$novo = static fn(): Cliente => new Cliente($base);
$n = 0;
$criarCliente = static function () use (&$n, $novo): Cliente {
    $n++;
    $c = $novo();
    $r = $c->post('/api/cadastro', ['nome' => "Cliente Teste $n", 'email' => "cliente$n@teste.com", 'telefone' => '(51) 99999-0000', 'senha' => 'senha12345']);
    if ($r['status'] !== 201) {
        throw new RuntimeException('falha ao criar cliente de teste');
    }
    return $c;
};

echo "\nConta e login\n";
$ana = $novo();
$r = $ana->post('/api/cadastro', ['nome' => 'Ana Souza', 'email' => 'ANA@teste.com', 'telefone' => '(51) 99999-1111', 'senha' => 'senha12345']);
confere('cadastro funciona', $r['status'] === 201);
$r = $novo()->post('/api/cadastro', ['nome' => 'Outra Ana', 'email' => 'ana@teste.com', 'telefone' => '51999990000', 'senha' => 'senha12345']);
confere('e-mail repetido é recusado (mesmo com maiúsculas)', $r['status'] === 409);
$r = $novo()->post('/api/cadastro', ['nome' => 'Fulano', 'email' => 'f@teste.com', 'telefone' => '51999990000', 'senha' => '123']);
confere('senha curta é recusada', $r['status'] === 400);
$r = $novo()->post('/api/cadastro', ['nome' => 'Fulano', 'email' => 'isso-nao-e-email', 'telefone' => '51999990000', 'senha' => 'senha12345']);
confere('e-mail inválido é recusado', $r['status'] === 400);
$r = $novo()->post('/api/login', ['email' => 'ana@teste.com', 'senha' => 'errada123']);
confere('senha errada é recusada', $r['status'] === 401);
$ana2 = $novo();
$r = $ana2->post('/api/login', ['email' => 'ana@teste.com', 'senha' => 'senha12345']);
confere('login correto funciona', $r['status'] === 200);
$r = $ana2->get('/api/eu');
confere('sessão reconhece quem está logado', ($r['dados']['usuario']['email'] ?? '') === 'ana@teste.com');
$cookieAntigo = $ana2->cookie;
$ana2->post('/api/logout');
$copia = $novo();
$copia->cookie = $cookieAntigo; // alguém que guardou o cookie de antes de sair
$r = $copia->get('/api/eu');
confere('depois de sair, o cookie antigo deixa de valer no servidor', array_key_exists('usuario', $r['dados']) && $r['dados']['usuario'] === null);
$r = $novo()->get('/api/agendamentos/meus');
confere('sem login não vê agendamentos', $r['status'] === 401);
$r = $novo()->get('/api/nao-existe');
confere('rota inexistente dá 404 em JSON', $r['status'] === 404 && isset($r['dados']['erro']));

echo "\nHorários livres\n";
$servicos = $novo()->get('/api/servicos')['dados'];
$relaxante = null;
$terapeutica = null;
foreach ($servicos as $s) {
    if ($s['nome'] === 'Massagem relaxante') { $relaxante = $s; }   // 50 min
    if ($s['nome'] === 'Massagem terapêutica') { $terapeutica = $s; } // 60 min
}
confere('serviços carregam com acentos corretos', $relaxante !== null && $terapeutica !== null && is_int($relaxante['id']));
$rid = $relaxante['id'];
$tid = $terapeutica['id'];
$horarios = static fn(Cliente $c, string $data) => $c->get("/api/horarios?data=$data&servico_id=$rid")['dados']['horarios'] ?? [];
$h = $horarios($novo(), '2026-11-09');
confere('segunda: começa 08:00 e a última sessão de 50 min começa 16:00 (termina 16:50, antes das 17:00)',
    ($h[0] ?? '') === '08:00' && end($h) === '16:00' && count($h) === 17, json_encode($h));
confere('sábado não tem horários', $horarios($novo(), '2026-11-14') === []);
confere('domingo não tem horários', $horarios($novo(), '2026-11-15') === []);
$h = $horarios($novo(), '2026-11-06');
confere('hoje: respeita antecedência mínima de 2h (primeiro horário 12:00)', ($h[0] ?? '') === '12:00', json_encode($h));
confere('dia passado não tem horários', $horarios($novo(), '2026-11-05') === []);
confere('além da janela de 60 dias não tem horários', $horarios($novo(), '2027-03-01') === []);
$r = $novo()->get('/api/horarios?data=lixo&servico_id=1');
confere('data inválida dá erro', $r['status'] === 400);

echo "\nAgendar e intervalo de 15 min\n";
$r = $ana->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-09T09:00']);
confere('agenda segunda 09:00 (50 min, termina 09:50)', $r['status'] === 201, json_encode($r));
$idAna = $r['dados']['agendamento']['id'] ?? 0;
$h = $horarios($novo(), '2026-11-09');
confere('09:00, 09:30 e 10:00 ficam bloqueados (sessão + 15 min de folga)', !in_array('09:00', $h) && !in_array('09:30', $h) && !in_array('10:00', $h), json_encode(array_slice($h, 0, 4)));
confere('10:30 volta a ficar livre', in_array('10:30', $h));

$bia = $criarCliente();
$r = $bia->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-09T09:00']);
confere('outra pessoa não consegue o mesmo horário', $r['status'] === 409);
$r = $bia->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-09T09:30']);
confere('nem um horário que invade a sessão da Ana', $r['status'] === 409);
$r = $bia->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-09T09:07']);
confere('horário fora da grade (09:07) é recusado', $r['status'] === 409);
$r = $bia->post('/api/agendamentos', ['servico_id' => $tid, 'inicio' => '2026-11-09T11:00']);
confere('Bia agenda 11:00 (60 min, termina 12:00)', $r['status'] === 201);
$h2 = $horarios($novo(), '2026-11-09');
confere('antes do 11:00 a folga de 15 min bloqueia 10:00 e 10:30', !in_array('10:30', $h2) && !in_array('10:00', $h2));
confere('depois das 12:00 só volta às 12:30', !in_array('12:00', $h2) && in_array('12:30', $h2));
$r = $bia->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-14T10:00']);
confere('sábado é recusado', $r['status'] === 409);
$r = $bia->post('/api/agendamentos', ['servico_id' => 9999, 'inicio' => '2026-11-10T10:00']);
confere('serviço inexistente é recusado', $r['status'] === 400);

echo "\nDuas pessoas ao mesmo tempo\n";
$grupo = [];
for ($i = 0; $i < 8; $i++) { $grupo[] = $criarCliente(); }
$status = Cliente::paralelo(array_map(static fn(Cliente $c) => [$c, 'POST', '/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-10T14:00']], $grupo));
confere('8 pessoas disputando o mesmo horário: só 1 consegue', count(array_filter($status, static fn($s) => $s === 201)) === 1, json_encode($status));
confere('e as outras 7 recebem "horário indisponível"', count(array_filter($status, static fn($s) => $s === 409)) === 7, json_encode($status));

echo "\nLimite de sessões futuras\n";
$caio = $criarCliente();
$marcados = [];
foreach (['2026-11-11', '2026-11-12', '2026-11-13'] as $dia) {
    $marcados[] = $caio->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => "{$dia}T09:00"])['status'];
}
confere('3 sessões futuras são aceitas', $marcados === [201, 201, 201]);
$r = $caio->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-16T09:00']);
confere('a 4ª é recusada', $r['status'] === 400);

echo "\nCancelar e remarcar (regra das 24h)\n";
$r = $bia->post("/api/agendamentos/$idAna/cancelar");
confere('ninguém cancela agendamento de outra pessoa', $r['status'] === 404);
$r = $ana->post("/api/agendamentos/$idAna/remarcar", ['inicio' => '2026-11-09T11:00']);
confere('remarcar para horário ocupado é recusado', $r['status'] === 409);
$r = $ana->get("/api/horarios?data=2026-11-09&agendamento_id=$idAna");
confere('ao remarcar, o horário atual aparece como livre', in_array('09:00', $r['dados']['horarios'] ?? []));
$r = $ana->post("/api/agendamentos/$idAna/remarcar", ['inicio' => '2026-11-09T15:00']);
confere('remarcar para horário livre funciona', $r['status'] === 200, json_encode($r));
confere('o horário antigo ficou livre de novo', in_array('09:00', $horarios($novo(), '2026-11-09')));

// Agendamento daqui a 23h (criado direto no banco, pois o site não permitiria)
$usuarioAna = (int) $pdo->query("SELECT id FROM usuarios WHERE email = 'ana@teste.com'")->fetchColumn();
$pdo->prepare("INSERT INTO agendamentos (usuario_id, servico_id, inicio, fim, duracao_min, preco_centavos) VALUES (?, ?, '2026-11-07 09:00:00', '2026-11-07 09:50:00', 50, 12000)")->execute([$usuarioAna, $rid]);
$perto = (int) $pdo->lastInsertId();
$r = $ana->post("/api/agendamentos/$perto/cancelar");
confere('com menos de 24h o cliente não cancela sozinho', $r['status'] === 400);
$r = $ana->post("/api/agendamentos/$perto/remarcar", ['inicio' => '2026-11-09T16:00']);
confere('com menos de 24h o cliente não remarca sozinho', $r['status'] === 400);
$r = $ana->post("/api/agendamentos/$idAna/cancelar");
confere('com mais de 24h o cliente cancela', $r['status'] === 200);
confere('horário cancelado volta para a lista', in_array('15:00', $horarios($novo(), '2026-11-09')));
$lista = $ana->get('/api/agendamentos/meus')['dados'];
$meuPerto = null;
foreach ($lista as $a) { if ($a['id'] === $perto) { $meuPerto = $a; } }
confere('a lista informa quando não dá para alterar pelo site', $meuPerto !== null && $meuPerto['pode_alterar'] === false);
confere('datas saem no formato do site (AAAA-MM-DDTHH:MM)', $meuPerto !== null && $meuPerto['inicio'] === '2026-11-07T09:00');

echo "\nÁrea da Kemily\n";
$r = $bia->get('/api/admin/agenda');
confere('cliente comum não entra na área da Kemily', $r['status'] === 403);
$r = $novo()->get('/api/admin/agenda');
confere('sem login também não', $r['status'] === 401);
$pdo->prepare("INSERT INTO usuarios (nome, email, telefone, senha_hash, papel) VALUES ('Kemily', 'kemily@teste.com', '', ?, 'admin')")->execute([password_hash('senhaadmin1', PASSWORD_BCRYPT)]);
$kemily = $novo();
$kemily->post('/api/login', ['email' => 'kemily@teste.com', 'senha' => 'senhaadmin1']);
$r = $kemily->get('/api/admin/agenda?de=2026-11-07&ate=2026-11-13');
confere('Kemily vê a agenda com nome e telefone dos clientes', $r['status'] === 200 && count($r['dados']['agendamentos'] ?? []) > 0 && !empty($r['dados']['agendamentos'][0]['cliente']));
$r = $kemily->post("/api/admin/agendamentos/$perto/concluir");
confere('atendimento que ainda não começou não pode ser concluído', $r['status'] === 400);

definirRelogio('2026-11-07T11:00'); // o tempo passa...
$r = $kemily->post("/api/admin/agendamentos/$perto/concluir");
confere('depois do horário, marca como concluído', $r['status'] === 200);
$r = $kemily->get('/api/admin/resumo?mes=2026-11')['dados'];
confere('ganhos do mês: R$ 120,00 recebidos (1 atendimento de 50 min)', ($r['recebido_centavos'] ?? 0) === 12000 && ($r['atendimentos_concluidos'] ?? 0) === 1 && ($r['minutos_trabalhados'] ?? 0) === 50, json_encode($r));
confere('previsão considera os agendados futuros', ($r['previsto_centavos'] ?? 0) > 0);
confere('conta o cancelamento', ($r['cancelados'] ?? 0) === 1);
confere('total por serviço aparece', ($r['por_servico'][0]['servico'] ?? '') === 'Massagem relaxante' && ($r['por_servico'][0]['centavos'] ?? 0) === 12000);
definirRelogio('2026-11-06T10:00');

$r = $kemily->chamar('POST', '/api/admin/bloqueios', ['inicio' => '2026-11-10T00:00', 'fim' => '2026-11-10T23:59', 'motivo' => 'Folga']);
confere('bloqueio de um dia é criado e avisa quem já estava marcado', $r['status'] === 201 && count($r['dados']['conflitos'] ?? []) === 1, json_encode($r['dados']));
confere('dia bloqueado não tem horários', $horarios($novo(), '2026-11-10') === []);
$r = $kemily->post('/api/admin/servicos', ['nome' => 'Pedras quentes', 'duracao_min' => 75, 'preco_centavos' => 18000]);
confere('Kemily cria serviço novo', $r['status'] === 201);
$r = $novo()->get('/api/servicos');
$achou = false;
foreach ($r['dados'] as $s) { if ($s['nome'] === 'Pedras quentes') { $achou = true; } }
confere('serviço novo aparece no site', $achou);
$r = $kemily->chamar('PUT', '/api/admin/servicos/' . $rid, ['nome' => 'Massagem relaxante', 'descricao' => 'x', 'duracao_min' => 50, 'preco_centavos' => 12000]);
confere('atualizar serviço sem mudar nada não dá erro', $r['status'] === 200);
$r = $kemily->post('/api/admin/servicos', ['nome' => '', 'duracao_min' => 5, 'preco_centavos' => -1]);
confere('serviço com dados inválidos é recusado', $r['status'] === 400);

echo "\nFlexibilidade da Kemily (encaixes fora do horário)\n";
$r = $bia->post('/api/admin/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-09T19:00', 'cliente_nome' => 'X']);
confere('cliente comum não usa o encaixe', $r['status'] === 403);
$r = $kemily->post('/api/admin/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-09T19:00', 'cliente_nome' => 'Dona Lurdes', 'cliente_telefone' => '(51) 98888-7777']);
$avisos = $r['dados']['agendamento']['avisos'] ?? [];
confere('Kemily marca às 19:00 (fora do expediente) para cliente sem conta', $r['status'] === 201 && count(array_filter($avisos, static fn($a) => str_contains($a, 'fora do expediente'))) === 1, json_encode($r['dados']));
$r = $kemily->post('/api/admin/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-14T10:00', 'cliente_nome' => 'Sábado Teste', 'preco_centavos' => 10000]);
confere('Kemily marca num sábado, com valor combinado diferente', $r['status'] === 201);
$r = $kemily->post('/api/admin/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-09T19:30', 'cliente_nome' => 'Choque']);
confere('mas duas sessões nunca se sobrepõem (19:30 choca com a das 19:00)', $r['status'] === 409 && str_contains($r['dados']['erro'] ?? '', 'Dona Lurdes'), json_encode($r['dados']));
$sobrou = (int) $pdo->query("SELECT COUNT(*) FROM usuarios WHERE nome = 'Choque'")->fetchColumn();
confere('e a cliente do encaixe recusado não fica cadastrada à toa', $sobrou === 0);
$r = $kemily->post('/api/admin/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-09T19:55', 'cliente_nome' => 'Colada']);
$avisos = $r['dados']['agendamento']['avisos'] ?? [];
confere('sessão colada (menos de 15 min) é aceita com aviso', $r['status'] === 201 && count(array_filter($avisos, static fn($a) => str_contains($a, '15 min'))) === 1, json_encode($r['dados']));
$r = $kemily->get('/api/admin/clientes?q=lurdes');
confere('Kemily acha a cliente pelo nome', count($r['dados']) === 1 && $r['dados'][0]['telefone'] === '51988887777' && $r['dados'][0]['email'] === '');
$r2 = $novo()->post('/api/login', ['email' => 'x@sem-conta.invalid', 'senha' => '!']);
confere('cliente sem conta não consegue fazer login', $r2['status'] === 401);
$idLurdes = $r['dados'][0]['id'];
$emailSemConta = (string) $pdo->query("SELECT email FROM usuarios WHERE id = $idLurdes")->fetchColumn();
$r2 = $novo()->post('/api/login', ['email' => $emailSemConta, 'senha' => '!']);
confere('nem tentando o e-mail interno com a senha "!"', $r2['status'] === 401);
$r = $kemily->post('/api/admin/agendamentos', ['servico_id' => $tid, 'inicio' => '2026-11-12T16:00', 'cliente_id' => $idLurdes]);
confere('marca para cliente que já existe, usando o cadastro dela', $r['status'] === 201);
$idEncaixe = $r['dados']['agendamento']['id'] ?? 0;
$r = $kemily->post("/api/admin/agendamentos/$idEncaixe/remarcar", ['inicio' => '2026-11-12T07:00']);
confere('Kemily remarca para qualquer horário (7:00)', $r['status'] === 200);
$r = $kemily->post("/api/admin/agendamentos/$idEncaixe/remarcar", ['inicio' => '2026-11-12T09:00']);
confere('remarcar para cima de outra sessão é recusado', $r['status'] === 409);
definirRelogio('2026-11-20T12:00');
$r = $kemily->get('/api/admin/agenda');
confere('sessões passadas não concluídas aparecem como pendentes', count($r['dados']['pendentes'] ?? []) > 0);
$r = $kemily->post("/api/admin/agendamentos/{$r['dados']['pendentes'][0]['id']}/cancelar");
confere('Kemily cancela sem a regra das 24h', $r['status'] === 200);
definirRelogio('2026-11-06T10:00');

echo "\nSenha: trocar e recuperar\n";
$dora = $criarCliente();
$r = $dora->post('/api/senha', ['atual' => 'errada', 'nova' => 'novasenha123']);
confere('trocar senha com a senha atual errada é recusado (e a pessoa continua logada)', $r['status'] === 403 && ($dora->get('/api/eu')['dados']['usuario']['id'] ?? 0) > 0);
$r = $dora->post('/api/senha', ['atual' => 'senha12345', 'nova' => '123']);
confere('nova senha curta é recusada', $r['status'] === 400);
$outroAparelho = $novo();
$outroAparelho->post('/api/login', ['email' => 'cliente' . $n . '@teste.com', 'senha' => 'senha12345']);
$r = $dora->post('/api/senha', ['atual' => 'senha12345', 'nova' => 'novasenha123']);
confere('trocar a própria senha funciona', $r['status'] === 200);
confere('a sessão atual continua valendo', ($dora->get('/api/eu')['dados']['usuario']['email'] ?? '') === 'cliente' . $n . '@teste.com');
confere('os outros aparelhos são desconectados', $outroAparelho->get('/api/eu')['dados']['usuario'] === null);
confere('a senha antiga não entra mais', $novo()->post('/api/login', ['email' => 'cliente' . $n . '@teste.com', 'senha' => 'senha12345'])['status'] === 401);
confere('a nova senha entra', $novo()->post('/api/login', ['email' => 'cliente' . $n . '@teste.com', 'senha' => 'novasenha123'])['status'] === 200);
$r = $novo()->post('/api/senha', ['atual' => 'x', 'nova' => 'novasenha123']);
confere('sem login não troca senha', $r['status'] === 401);

$todas = $kemily->get('/api/admin/clientes')['dados'];
$doraId = 0;
foreach ($todas as $c) { if ($c['email'] === 'cliente' . $n . '@teste.com') { $doraId = $c['id']; } }
confere('a lista de clientes mostra conta, sessões realizadas e próxima sessão', $doraId > 0 && array_key_exists('sessoes', $todas[0]) && array_key_exists('proxima', $todas[0]) && is_bool($todas[0]['tem_conta']));
$r = $bia->post("/api/admin/clientes/$doraId/redefinir-senha");
confere('cliente comum não redefine senha de ninguém', $r['status'] === 403);
$r = $kemily->post("/api/admin/clientes/$doraId/redefinir-senha");
$temp = $r['dados']['senha_temporaria'] ?? '';
confere('Kemily gera uma senha temporária de 10 caracteres', $r['status'] === 200 && strlen($temp) === 10, json_encode($r['dados']));
confere('a cliente é desconectada ao redefinir', $dora->get('/api/eu')['dados']['usuario'] === null);
confere('a senha temporária entra', $novo()->post('/api/login', ['email' => 'cliente' . $n . '@teste.com', 'senha' => $temp])['status'] === 200);
confere('a senha anterior deixa de valer', $novo()->post('/api/login', ['email' => 'cliente' . $n . '@teste.com', 'senha' => 'novasenha123'])['status'] === 401);
$semConta = 0;
foreach ($kemily->get('/api/admin/clientes?q=lurdes')['dados'] as $c) { $semConta = $c['id']; }
$r = $kemily->post("/api/admin/clientes/$semConta/redefinir-senha");
confere('cliente sem conta no site não tem senha para redefinir', $r['status'] === 400);

echo "\nPerfil da cliente (dados e informações importantes)\n";
$lia = $criarCliente();
$liaN = $n;
confere('sem login não vê o perfil', $novo()->get('/api/perfil')['status'] === 401);
confere('sem login não altera o perfil', $novo()->chamar('PUT', '/api/perfil', ['nome' => 'Fulana de Tal', 'email' => 'f@teste.com', 'telefone' => '51999990000'])['status'] === 401);
$r = $lia->get('/api/perfil');
confere('o perfil mostra nome, e-mail, telefone e informações (vazias no começo)', $r['status'] === 200 && $r['dados']['perfil']['nome'] === "Cliente Teste $liaN" && $r['dados']['perfil']['observacoes'] === '', json_encode($r['dados']));
$r = $lia->chamar('PUT', '/api/perfil', ['nome' => 'Lia Mendes', 'email' => "cliente$liaN@teste.com", 'telefone' => '(51) 98888-1234', 'observacoes' => "Alergia a óleo de amêndoas.\nTenho hérnia de disco."]);
confere('altera nome, telefone e informações importantes', $r['status'] === 200 && $r['dados']['perfil']['nome'] === 'Lia Mendes' && $r['dados']['perfil']['telefone'] === '51988881234', json_encode($r['dados']));
$r = $lia->get('/api/perfil')['dados']['perfil'];
confere('o que foi salvo continua lá (com acentos e quebra de linha)', $r['observacoes'] === "Alergia a óleo de amêndoas.\nTenho hérnia de disco.");
confere('telefone inválido é recusado', $lia->chamar('PUT', '/api/perfil', ['nome' => 'Lia Mendes', 'email' => "cliente$liaN@teste.com", 'telefone' => '123', 'observacoes' => ''])['status'] === 400);
confere('nome curto demais é recusado', $lia->chamar('PUT', '/api/perfil', ['nome' => 'Li', 'email' => "cliente$liaN@teste.com", 'telefone' => '51988881234', 'observacoes' => ''])['status'] === 400);
$lia->chamar('PUT', '/api/perfil', ['nome' => 'Lia Mendes', 'email' => "cliente$liaN@teste.com", 'telefone' => '51988881234', 'observacoes' => str_repeat('a', 1500)]);
confere('informações muito longas são cortadas em 1000 caracteres', mb_strlen($lia->get('/api/perfil')['dados']['perfil']['observacoes']) === 1000);
$lia->chamar('PUT', '/api/perfil', ['nome' => 'Lia Mendes', 'email' => "cliente$liaN@teste.com", 'telefone' => '51988881234', 'observacoes' => "Alergia a óleo de amêndoas.\nTenho hérnia de disco."]);
$r = $lia->chamar('PUT', '/api/perfil', ['nome' => 'Lia Mendes', 'email' => 'lia.nova@teste.com', 'telefone' => '51988881234', 'observacoes' => '']);
confere('trocar o e-mail sem informar a senha é recusado', $r['status'] === 403);
$r = $lia->chamar('PUT', '/api/perfil', ['nome' => 'Lia Mendes', 'email' => 'lia.nova@teste.com', 'telefone' => '51988881234', 'observacoes' => '', 'senha_atual' => 'errada']);
confere('trocar o e-mail com senha errada é recusado', $r['status'] === 403);
$r = $lia->chamar('PUT', '/api/perfil', ['nome' => 'Lia Mendes', 'email' => 'ana@teste.com', 'telefone' => '51988881234', 'observacoes' => '', 'senha_atual' => 'senha12345']);
confere('e-mail que já é de outra pessoa é recusado', $r['status'] === 409);
$r = $lia->chamar('PUT', '/api/perfil', ['nome' => 'Lia Mendes', 'email' => 'LIA.nova@teste.com', 'telefone' => '51988881234', 'observacoes' => 'Alergia a óleo de amêndoas.', 'senha_atual' => 'senha12345']);
confere('trocar o e-mail com a senha certa funciona', $r['status'] === 200 && $r['dados']['perfil']['email'] === 'lia.nova@teste.com', json_encode($r['dados']));
confere('o login passa a ser pelo e-mail novo', $novo()->post('/api/login', ['email' => 'lia.nova@teste.com', 'senha' => 'senha12345'])['status'] === 200 && $novo()->post('/api/login', ['email' => "cliente$liaN@teste.com", 'senha' => 'senha12345'])['status'] === 401);
$lia->chamar('PUT', '/api/perfil', ['nome' => 'Lia Mendes', 'email' => 'lia.nova@teste.com', 'telefone' => '51988881234', 'observacoes' => "Alergia a óleo de amêndoas.\nTenho hérnia de disco."]);
$r = $lia->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-17T14:00']);
confere('a cliente agenda normalmente depois de mexer no perfil', $r['status'] === 201, json_encode($r['dados']));
$r = $kemily->get('/api/admin/agenda?de=2026-11-17&ate=2026-11-17');
$achouLia = null;
foreach ($r['dados']['agendamentos'] ?? [] as $a) { if ($a['cliente'] === 'Lia Mendes') { $achouLia = $a; } }
confere('a Kemily vê as informações importantes na agenda', $achouLia !== null && str_contains($achouLia['observacoes'], 'hérnia'), json_encode($achouLia));
$r = $kemily->get('/api/admin/clientes?q=Lia');
confere('e na lista de clientes', ($r['dados'][0]['observacoes'] ?? '') !== '' && str_contains($r['dados'][0]['observacoes'], 'amêndoas'));
$lista = $lia->get('/api/agendamentos/meus')['dados'];
confere('o histórico da cliente traz a sessão marcada (status e datas)', count($lista) === 1 && $lista[0]['status'] === 'agendado' && $lista[0]['inicio'] === '2026-11-17T14:00');

echo "\nDias e horários de atendimento (painel da Kemily)\n";
confere('cliente comum não vê nem muda os horários', $bia->get('/api/admin/expediente')['status'] === 403 && $bia->chamar('PUT', '/api/admin/expediente', ['dias' => []])['status'] === 403);
confere('sem login também não', $novo()->get('/api/admin/expediente')['status'] === 401);
$r = $kemily->get('/api/admin/expediente');
$original = $r['dados']['dias'] ?? [];
confere('mostra os 7 dias: segunda a sexta atendem (08:00-17:00), sábado e domingo não', count($original) === 7 && $original[1]['ativo'] === true && $original[1]['abre'] === '08:00' && $original[1]['fecha'] === '17:00' && $original[6]['ativo'] === false && $original[0]['ativo'] === false, json_encode($original));
$com = static function (array $mudancas) use ($original): array {
    $dias = $original;
    foreach ($mudancas as $dia => $campos) { $dias[$dia] = array_merge($dias[$dia], $campos); }
    return ['dias' => array_values($dias)];
};
$ruim = [
    'começar depois de terminar' => $com([1 => ['abre' => '17:00', 'fecha' => '08:00']]),
    'hora inexistente (25:00)' => $com([1 => ['fecha' => '25:00']]),
    'pausa fora do expediente' => $com([1 => ['pausa_ini' => '07:00', 'pausa_fim' => '08:30']]),
    'pausa sem o horário final' => $com([1 => ['pausa_ini' => '12:00', 'pausa_fim' => '']]),
    'pausa invertida' => $com([1 => ['pausa_ini' => '13:00', 'pausa_fim' => '12:00']]),
    'faltando dias' => ['dias' => array_slice($original, 0, 6)],
    'dia repetido' => ['dias' => array_merge(array_slice($original, 0, 6), [$original[0]])],
];
foreach ($ruim as $nome => $corpo) {
    confere("recusa horário inválido: $nome", $kemily->chamar('PUT', '/api/admin/expediente', $corpo)['status'] === 400);
}
confere('depois de tentativas inválidas nada mudou (terça ainda tem horário)', count($horarios($novo(), '2026-11-17')) > 0);

$r = $kemily->chamar('PUT', '/api/admin/expediente', $com([
    2 => ['ativo' => false],
    3 => ['abre' => '10:00', 'fecha' => '14:00', 'pausa_ini' => '12:00', 'pausa_fim' => '13:00'],
    6 => ['ativo' => true, 'abre' => '09:00', 'fecha' => '12:00'],
]));
confere('a Kemily salva: não atende terça, quarta 10-14h com pausa 12-13h, sábado 9-12h', $r['status'] === 200, json_encode($r['dados']));
confere('terça passa a não ter horários no site', $horarios($novo(), '2026-11-17') === []);
$h = $horarios($novo(), '2026-11-18');
confere('quarta: 10:00 até 14:00 respeitando a pausa (sessão não invade 12:00-13:00)', $h === ['10:00', '10:30', '11:00', '13:00'], json_encode($h));
$h = $horarios($novo(), '2026-11-21');
confere('sábado passa a ter horários (09:00 a 11:00 para 50 min)', $h === ['09:00', '09:30', '10:00', '10:30', '11:00'], json_encode($h));
confere('segunda continua igual (não mexeu)', ($horarios($novo(), '2026-11-23')[0] ?? '') === '08:00');
$cfgSite = $novo()->get('/api/config')['dados'];
confere('o site fica sabendo os dias de atendimento (seg, qua, qui, sex, sáb)', $cfgSite['diasAtendimento'] === [1, 3, 4, 5, 6], json_encode($cfgSite['diasAtendimento']));
$nomesAfetadas = array_column($r['dados']['conflitos'] ?? [], 'cliente');
confere('avisa quem já estava marcada e deixou de caber (terça e quarta cedo)', in_array('Lia Mendes', $nomesAfetadas) && count($nomesAfetadas) >= 2, json_encode($nomesAfetadas));
confere('mas não reclama de encaixes que já eram fora do horário antes', !in_array('Dona Lurdes', $nomesAfetadas));
$r = $lia->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-18T12:00']);
confere('cliente não consegue marcar dentro da pausa', $r['status'] === 409);
$r = $lia->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-17T09:00']);
confere('nem num dia em que a Kemily não atende', $r['status'] === 409);
$r = $lia->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-18T10:00']);
confere('mas marca normalmente em horário livre', $r['status'] === 201, json_encode($r['dados']));
$r = $kemily->post('/api/admin/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-18T12:15', 'cliente_nome' => 'Encaixe na pausa']);
$avisos = $r['dados']['agendamento']['avisos'] ?? [];
confere('encaixe da Kemily na pausa é aceito com aviso', $r['status'] === 201 && count(array_filter($avisos, static fn($a) => str_contains($a, 'pausa'))) === 1, json_encode($r['dados']));

$r = $kemily->chamar('PUT', '/api/admin/expediente', ['dias' => $original]);
confere('a Kemily volta ao horário antigo', $r['status'] === 200);
confere('terça volta a ter horários', count($horarios($novo(), '2026-11-24')) > 0 && $horarios($novo(), '2026-11-21') === []);

echo "\nFotos enviadas pelo painel\n";
$gerar = static function (string $tipo): string {
    $im = imagecreatetruecolor(24, 16);
    imagefilledrectangle($im, 0, 0, 23, 15, imagecolorallocate($im, 74, 89, 66));
    ob_start();
    match ($tipo) { 'png' => imagepng($im), 'webp' => imagewebp($im), default => imagejpeg($im) };
    return (string) ob_get_clean();
};
$jpg = $gerar('jpeg');
$tinaImg = $criarCliente();
confere('sem login não envia imagem', $novo()->bruto('POST', '/api/admin/imagens', $jpg, 'image/jpeg')['status'] === 401);
confere('cliente comum não envia imagem', $tinaImg->bruto('POST', '/api/admin/imagens', $jpg, 'image/jpeg')['status'] === 403);
confere('só aceita corpo de imagem (tipo JSON é recusado)', $kemily->bruto('POST', '/api/admin/imagens', $jpg, 'application/json')['status'] === 415);
confere('arquivo que finge ser imagem é recusado', $kemily->bruto('POST', '/api/admin/imagens', '<?php echo 1; ?> não sou imagem', 'image/jpeg')['status'] === 400);
confere('SVG (pode conter script) é recusado', $kemily->bruto('POST', '/api/admin/imagens', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml')['status'] === 400);
confere('imagem enorme (mais de 2 MB) é recusada', $kemily->bruto('POST', '/api/admin/imagens', $jpg . str_repeat("\0", 2200000), 'image/jpeg')['status'] === 413);
$r = $kemily->bruto('POST', '/api/admin/imagens', $jpg, 'image/jpeg');
$imgA = $r['dados']['id'] ?? 0;
confere('envia uma foto JPG', $r['status'] === 201 && $imgA > 0, $r['corpo']);
confere('aceita PNG', $kemily->bruto('POST', '/api/admin/imagens', $gerar('png'), 'image/png')['status'] === 201);
if (function_exists('imagewebp')) {
    confere('aceita WEBP', $kemily->bruto('POST', '/api/admin/imagens', $gerar('webp'), 'image/webp')['status'] === 201);
}
$r = $novo()->bruto('GET', "/api/imagem/$imgA");
confere('qualquer visitante vê a foto (e é a mesma que foi enviada)', $r['status'] === 200 && $r['corpo'] === $jpg && stripos($r['cabecalhos'], 'Content-Type: image/jpeg') !== false);
confere('a foto vem com cache longo e nosniff', stripos($r['cabecalhos'], 'immutable') !== false && stripos($r['cabecalhos'], 'nosniff') !== false);
confere('navegador que já tem a foto recebe 304 (não baixa de novo)', $novo()->bruto('GET', "/api/imagem/$imgA", null, 'text/plain', ['If-None-Match: "img-' . $imgA . '"'])['status'] === 304);
confere('foto que não existe dá 404', $novo()->bruto('GET', '/api/imagem/999999')['status'] === 404);

echo "\nImagem de cada serviço\n";
confere('cliente comum não troca a imagem do serviço', $tinaImg->chamar('PUT', "/api/admin/servicos/$rid/imagem", ['imagem_id' => $imgA])['status'] === 403);
confere('serviço inexistente dá 404', $kemily->chamar('PUT', '/api/admin/servicos/99999/imagem', ['imagem_id' => $imgA])['status'] === 404);
confere('imagem inexistente é recusada', $kemily->chamar('PUT', "/api/admin/servicos/$rid/imagem", ['imagem_id' => 999999])['status'] === 400);
confere('serviço começa sem imagem própria', array_column($novo()->get('/api/servicos')['dados'], 'imagem_id', 'id')[$rid] === null);
$r = $kemily->chamar('PUT', "/api/admin/servicos/$rid/imagem", ['imagem_id' => $imgA]);
confere('a Kemily troca a imagem do serviço', $r['status'] === 200 && $r['dados']['imagem_id'] === $imgA);
confere('o site público já recebe a imagem nova', array_column($novo()->get('/api/servicos')['dados'], 'imagem_id', 'id')[$rid] === $imgA);
confere('o painel também vê', array_column($kemily->get('/api/admin/servicos')['dados'], 'imagem_id', 'id')[$rid] === $imgA);
// limpeza de fotos que ninguém usa mais
$imgB = $kemily->bruto('POST', '/api/admin/imagens', $gerar('png'), 'image/png')['dados']['id'];
$imgC = $kemily->bruto('POST', '/api/admin/imagens', $jpg, 'image/jpeg')['dados']['id'];
$pdo->exec("UPDATE imagens SET criado_em = NOW() - INTERVAL 2 DAY WHERE id IN ($imgA, $imgB)");
$kemily->chamar('PUT', "/api/admin/servicos/$rid/imagem", ['imagem_id' => $imgB]);
confere('a foto antiga (sem uso) é apagada', $novo()->bruto('GET', "/api/imagem/$imgA")['status'] === 404);
confere('a foto em uso continua', $novo()->bruto('GET', "/api/imagem/$imgB")['status'] === 200);
confere('foto enviada há pouco e ainda não usada não é apagada', $novo()->bruto('GET', "/api/imagem/$imgC")['status'] === 200);
$r = $kemily->chamar('PUT', "/api/admin/servicos/$rid/imagem", ['imagem_id' => null]);
confere('voltar à imagem original', $r['status'] === 200 && array_column($novo()->get('/api/servicos')['dados'], 'imagem_id', 'id')[$rid] === null);

echo "\nSobre mim e cursos (editáveis no painel)\n";
$r = $novo()->get('/api/site')['dados'];
confere('no começo o site usa o texto padrão (nada salvo, sem cursos)', $r['sobre']['texto'] === '' && $r['sobre']['foto_id'] === null && $r['cursos'] === [] && $r['banner'] === null, json_encode($r));
confere('cliente comum não vê o editor do site', $tinaImg->get('/api/admin/site')['status'] === 403 && $tinaImg->chamar('PUT', '/api/admin/sobre', ['texto' => 'x'])['status'] === 403);
confere('sem login também não', $novo()->chamar('PUT', '/api/admin/sobre', ['texto' => 'x'])['status'] === 401);
$r = $kemily->get('/api/admin/site')['dados'];
confere('o editor já vem com o texto atual do site para ela alterar', str_contains($r['sobre']['texto'], 'Especialista em massoterapia') && $r['cursos'] === []);
$fotoSobre = $kemily->bruto('POST', '/api/admin/imagens', $jpg, 'image/jpeg')['dados']['id'];
$texto = "Primeiro parágrafo da Kemily.\n\nSegundo parágrafo com acentuação: formação em massoterapia <b>não é HTML</b>.";
$r = $kemily->chamar('PUT', '/api/admin/sobre', ['texto' => $texto, 'foto_id' => $fotoSobre, 'cursos' => [
    ['titulo' => 'Massoterapia clínica', 'detalhe' => 'Instituto Exemplo · 2024'],
    ['titulo' => 'Drenagem avançada', 'detalhe' => ''],
    ['titulo' => '', 'detalhe' => ''],
]]);
confere('a Kemily salva texto, foto e cursos (linha em branco é ignorada)', $r['status'] === 200 && count($r['dados']['cursos']) === 2, json_encode($r['dados']));
$p = $novo()->get('/api/site')['dados'];
confere('o site público mostra o texto, a foto e os cursos na ordem', $p['sobre']['texto'] === $texto && $p['sobre']['foto_id'] === $fotoSobre && array_column($p['cursos'], 'titulo') === ['Massoterapia clínica', 'Drenagem avançada'] && $p['cursos'][0]['detalhe'] === 'Instituto Exemplo · 2024', json_encode($p));
$r = $kemily->chamar('PUT', '/api/admin/sobre', ['texto' => $texto, 'foto_id' => $fotoSobre, 'cursos' => [['titulo' => 'Drenagem avançada', 'detalhe' => ''], ['titulo' => 'Massoterapia clínica', 'detalhe' => 'Instituto Exemplo · 2024']]]);
confere('mudar a ordem dos cursos funciona', array_column($novo()->get('/api/site')['dados']['cursos'], 'titulo') === ['Drenagem avançada', 'Massoterapia clínica']);
confere('curso sem nome é recusado', $kemily->chamar('PUT', '/api/admin/sobre', ['texto' => $texto, 'cursos' => [['titulo' => '', 'detalhe' => 'só detalhe']]])['status'] === 400);
confere('mais de 30 cursos é recusado', $kemily->chamar('PUT', '/api/admin/sobre', ['texto' => $texto, 'cursos' => array_fill(0, 31, ['titulo' => 'x', 'detalhe' => ''])])['status'] === 400);
confere('foto inexistente é recusada', $kemily->chamar('PUT', '/api/admin/sobre', ['texto' => $texto, 'foto_id' => 999999, 'cursos' => []])['status'] === 400);
confere('depois das recusas o que estava salvo continua', count($novo()->get('/api/site')['dados']['cursos']) === 2);
$kemily->chamar('PUT', '/api/admin/sobre', ['texto' => str_repeat('a', 3500), 'foto_id' => $fotoSobre, 'cursos' => []]);
confere('texto muito longo é cortado em 3000 caracteres', mb_strlen($novo()->get('/api/site')['dados']['sobre']['texto']) === 3000 && $novo()->get('/api/site')['dados']['cursos'] === []);
$fotoSobre2 = $kemily->bruto('POST', '/api/admin/imagens', $gerar('png'), 'image/png')['dados']['id'];
$pdo->exec("UPDATE imagens SET criado_em = NOW() - INTERVAL 2 DAY WHERE id = $fotoSobre");
$kemily->chamar('PUT', '/api/admin/sobre', ['texto' => "Especialista em massoterapia e bem-estar, com foco em proporcionar atendimento personalizado para alívio de dores e renovação do equilíbrio físico e mental.\n\nCada atendimento é pensado para respeitar as necessidades de cada pessoa, proporcionando um momento de cuidado, relaxamento e conexão com o próprio corpo.\n\nNosso espaço oferece um ambiente calmo e acolhedor, preparado para que você tenha uma experiência de cuidado e bem-estar.", 'foto_id' => $fotoSobre2, 'cursos' => []]);
$p = $novo()->get('/api/site')['dados'];
confere('texto igual ao padrão volta a usar o padrão do site', $p['sobre']['texto'] === '' && $p['sobre']['foto_id'] === $fotoSobre2);
confere('a foto antiga do Sobre mim é apagada ao trocar', $novo()->bruto('GET', "/api/imagem/$fotoSobre")['status'] === 404 && $novo()->bruto('GET', "/api/imagem/$fotoSobre2")['status'] === 200);
$kemily->chamar('PUT', '/api/admin/sobre', ['texto' => '', 'foto_id' => null, 'cursos' => []]);
confere('voltar à foto original', $novo()->get('/api/site')['dados']['sobre']['foto_id'] === null);

echo "\nAviso e bloqueio de férias\n";
$tina = $criarCliente();
confere('cliente comum não mexe nas férias', $tina->chamar('PUT', '/api/admin/ferias', ['inicio' => '2026-11-16', 'fim' => '2026-11-20'])['status'] === 403 && $novo()->chamar('PUT', '/api/admin/ferias', [])['status'] === 401);
foreach ([
    'só a data inicial' => ['inicio' => '2026-11-16', 'fim' => ''],
    'data final antes da inicial' => ['inicio' => '2026-11-20', 'fim' => '2026-11-16'],
    'data inexistente (31/02)' => ['inicio' => '2026-02-31', 'fim' => '2026-03-05'],
    'férias que já terminaram' => ['inicio' => '2026-10-01', 'fim' => '2026-10-10'],
    'daqui a mais de 2 anos' => ['inicio' => '2029-01-01', 'fim' => '2029-01-10'],
] as $nome => $corpo) {
    confere("recusa férias inválidas: $nome", $kemily->chamar('PUT', '/api/admin/ferias', $corpo)['status'] === 400);
}
confere('sem férias não há aviso', $novo()->get('/api/site')['dados']['banner'] === null);
$r = $kemily->chamar('PUT', '/api/admin/ferias', ['inicio' => '2026-11-16', 'fim' => '2026-11-20', 'mensagem' => 'Volto dia 21! Recados pelo WhatsApp.']);
$conf = array_column($r['dados']['conflitos'] ?? [], 'cliente');
confere('a Kemily salva as férias (segunda a sexta, daqui a 10 dias)', $r['status'] === 200, json_encode($r['dados']));
confere('avisa quem já estava marcada nesse período', in_array('Lia Mendes', $conf), json_encode($conf));
$b = $novo()->get('/api/site')['dados']['banner'];
confere('o aviso de PREVISÃO aparece no site (com o dia da volta e o recado)', ($b['tipo'] ?? '') === 'previsao' && $b['inicio'] === '2026-11-16' && $b['fim'] === '2026-11-20' && $b['volta'] === '2026-11-21' && str_contains($b['mensagem'], 'Volto dia 21'), json_encode($b));
confere('os dias de férias ficam sem horários', $horarios($novo(), '2026-11-16') === [] && $horarios($novo(), '2026-11-18') === [] && $horarios($novo(), '2026-11-20') === []);
confere('o dia seguinte às férias volta ao normal', count($horarios($novo(), '2026-11-23')) > 0);
$r = $tina->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-18T10:00']);
confere('cliente não consegue marcar durante as férias', $r['status'] === 409);
$r = $tina->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-23T10:00']);
confere('mas marca normalmente depois da volta', $r['status'] === 201, json_encode($r['dados']));
$r = $kemily->post('/api/admin/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-11-19T10:00', 'cliente_nome' => 'Encaixe nas férias']);
$av = $r['dados']['agendamento']['avisos'] ?? [];
confere('encaixe da Kemily nas férias é aceito, com aviso', $r['status'] === 201 && count(array_filter($av, static fn($a) => str_contains($a, 'férias'))) === 1, json_encode($r['dados']));
definirRelogio('2026-11-18T09:00');
$b = $novo()->get('/api/site')['dados']['banner'];
confere('durante as férias o aviso muda para "estou de férias"', ($b['tipo'] ?? '') === 'agora' && $b['volta'] === '2026-11-21', json_encode($b));
definirRelogio('2026-11-21T09:00');
confere('depois das férias o aviso some sozinho', $novo()->get('/api/site')['dados']['banner'] === null);
definirRelogio('2026-11-06T10:00');
$r = $kemily->chamar('PUT', '/api/admin/ferias', ['inicio' => '2026-12-28', 'fim' => '2027-01-10', 'mensagem' => '']);
confere('férias longe (mais de 30 dias): salvas, mas o aviso ainda não aparece', $r['status'] === 200 && $r['dados']['banner'] === null && $novo()->get('/api/site')['dados']['banner'] === null && $r['dados']['ferias']['inicio'] === '2026-12-28');
$r = $kemily->chamar('PUT', '/api/admin/ferias', ['inicio' => '', 'fim' => '', 'mensagem' => '']);
confere('remover o aviso de férias', $r['status'] === 200 && $r['dados']['ferias']['inicio'] === '' && $novo()->get('/api/site')['dados']['banner'] === null);
confere('e os horários voltam', count($horarios($novo(), '2026-11-18')) > 0);

echo "\nLembrete de sessão pelo WhatsApp\n";
$cfgPub = $novo()->get('/api/config')['dados'];
confere('o endereço do atendimento está na configuração do site', str_contains($cfgPub['endereco'], 'Garopaba') && str_contains($cfgPub['endereco'], 'João Nicomedes Lentz, 603'), $cfgPub['endereco']);
$bete = $criarCliente();
$bete->chamar('PUT', '/api/perfil', ['nome' => 'Bete Lembrete', 'email' => 'bete.lembrete@teste.com', 'telefone' => '51977776666', 'observacoes' => '', 'senha_atual' => 'senha12345']);
definirRelogio('2026-12-01T10:00'); // terça
$r1 = $bete->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-12-02T14:00']);   // amanhã
$r2 = $bete->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-12-04T09:00']);   // daqui a 3 dias
$r3 = $bete->post('/api/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-12-09T09:00']);   // longe demais
confere('cliente marca 3 sessões para o teste', $r1['status'] === 201 && $r2['status'] === 201 && $r3['status'] === 201, json_encode([$r1['dados'], $r2['dados'], $r3['dados']]));
$idAmanha = $r1['dados']['agendamento']['id'] ?? $r1['dados']['id'] ?? 0;
confere('cliente comum não vê os lembretes', $bete->get('/api/admin/lembretes')['status'] === 403 && $novo()->get('/api/admin/lembretes')['status'] === 401);
$l = $kemily->get('/api/admin/lembretes')['dados']['lembretes'] ?? [];
$meus = array_values(array_filter($l, static fn($x) => $x['cliente'] === 'Bete Lembrete'));
confere('a lista traz as sessões dos próximos 3 dias (amanhã e dia 04), sem a de dia 09', count($meus) === 2 && $meus[0]['inicio'] === '2026-12-02T14:00' && $meus[1]['inicio'] === '2026-12-04T09:00', json_encode($meus));
confere('cada item traz telefone e serviço para montar a mensagem', ($meus[0]['telefone'] ?? '') === '51977776666' && ($meus[0]['servico'] ?? '') !== '');
confere('cliente comum não marca lembrete como enviado', $bete->post("/api/admin/agendamentos/{$meus[0]['id']}/lembrete")['status'] === 403);
$r = $kemily->post("/api/admin/agendamentos/{$meus[0]['id']}/lembrete");
confere('a Kemily marca o lembrete como enviado', $r['status'] === 200 && $r['dados']['lembrete_em'] === '2026-12-01T10:00', json_encode($r['dados']));
$l = $kemily->get('/api/admin/lembretes')['dados']['lembretes'];
confere('quem já recebeu sai da lista de "a enviar"', count(array_filter($l, static fn($x) => $x['cliente'] === 'Bete Lembrete')) === 1);
$ag = $kemily->get('/api/admin/agenda?de=2026-12-02&ate=2026-12-02')['dados']['agendamentos'];
$bAg = array_values(array_filter($ag, static fn($x) => $x['cliente'] === 'Bete Lembrete'))[0] ?? [];
confere('a agenda mostra quando o lembrete foi enviado', ($bAg['lembrete_em'] ?? '') === '2026-12-01T10:00', json_encode($bAg));
confere('lembrete de sessão que não existe dá 404', $kemily->post('/api/admin/agendamentos/999999/lembrete')['status'] === 404);
$r = $bete->post("/api/agendamentos/{$meus[0]['id']}/remarcar", ['inicio' => '2026-12-03T15:00']);
$ag = $kemily->get('/api/admin/agenda?de=2026-12-03&ate=2026-12-03')['dados']['agendamentos'];
$bAg = array_values(array_filter($ag, static fn($x) => $x['cliente'] === 'Bete Lembrete'))[0] ?? [];
confere('se a sessão for remarcada, o lembrete volta a ser "não enviado"', $r['status'] === 200 && array_key_exists('lembrete_em', $bAg) && $bAg['lembrete_em'] === null, json_encode([$r['dados'], $bAg]));
$kemily->post("/api/agendamentos/{$meus[0]['id']}/cancelar");
$bete->post("/api/agendamentos/{$meus[0]['id']}/cancelar");
confere('sessão cancelada não pede lembrete', count(array_filter($kemily->get('/api/admin/lembretes')['dados']['lembretes'], static fn($x) => $x['id'] === $meus[0]['id'])) === 0);
$semFone = $kemily->post('/api/admin/agendamentos', ['servico_id' => $rid, 'inicio' => '2026-12-02T10:00', 'cliente_nome' => 'Sem Telefone']);
confere('cliente sem telefone não aparece na lista de lembretes', count(array_filter($kemily->get('/api/admin/lembretes')['dados']['lembretes'], static fn($x) => $x['cliente'] === 'Sem Telefone')) === 0 && $semFone['status'] === 201);
definirRelogio('2026-11-06T10:00');

echo "\nAtualização de um banco antigo (sem horários, informações, fotos nem textos)\n";
$zerar = static function () use ($pdo): void {
    foreach (['expediente', 'imagens', 'configuracoes', 'cursos'] as $t) {
        $pdo->exec("DROP TABLE IF EXISTS $t");
    }
    $pdo->exec('ALTER TABLE usuarios DROP COLUMN observacoes');
    $pdo->exec('ALTER TABLE servicos DROP COLUMN imagem_id');
    $pdo->exec('ALTER TABLE agendamentos DROP COLUMN lembrete_em');
};
$zerar();
$cmd = 'DB_NAME=' . escapeshellarg($bancoTeste) . ' php ' . escapeshellarg("$raiz/scripts/atualizar-banco.php") . ' 2>&1';
$saida = [];
exec($cmd, $saida, $codigo);
$texto = implode("\n", $saida);
confere('o script atualiza o banco antigo', $codigo === 0 && str_contains($texto, 'observacoes') && str_contains($texto, 'horários') && str_contains($texto, 'imagem_id') && str_contains($texto, 'configuracoes') && str_contains($texto, 'lembrete_em'), $texto);
confere('recria os horários padrão (5 dias)', (int) $pdo->query('SELECT COUNT(*) FROM expediente WHERE ativo = 1')->fetchColumn() === 5);
confere('e guarda a versão do banco', $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'esquema'")->fetchColumn() === '4');
$saida = [];
exec($cmd, $saida, $codigo);
confere('rodar de novo não faz nada (e não dá erro)', $codigo === 0 && str_contains(implode("\n", $saida), 'em dia'));
$zerar();
$r = $novo()->get('/api/config');
confere('sem rodar nada: o próprio site se atualiza na primeira visita', $r['status'] === 200 && $r['dados']['diasAtendimento'] === [1, 2, 3, 4, 5], json_encode($r['dados']));
confere('e a parte nova (Sobre mim, fotos, serviços) também funciona', $novo()->get('/api/site')['status'] === 200 && $novo()->get('/api/servicos')['status'] === 200 && $lia->get('/api/perfil')['status'] === 200 && $kemily->get('/api/admin/lembretes')['status'] === 200);

echo "\nProteção contra tentativas de senha\n";
$alvo = $novo();
$ultimo = 0;
for ($i = 0; $i < 11; $i++) {
    $ultimo = $alvo->post('/api/login', ['email' => 'ana@teste.com', 'senha' => "errada$i"])['status'];
}
confere('depois de 10 erros seguidos o login é travado (429)', $ultimo === 429, "status $ultimo");
$r = $alvo->post('/api/login', ['email' => 'ana@teste.com', 'senha' => 'senha12345']);
confere('e nem a senha certa entra enquanto estiver travado', $r['status'] === 429);

echo "\n$passou verificações ok, $falhou com falha.\n\n";
exit($falhou ? 1 : 0);
