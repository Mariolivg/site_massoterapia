<?php
declare(strict_types=1);

// ---------- Configuração pública (o site usa para não "decorar" regras) ----------
function rota_config(array $m): void
{
    $ativos = array_values(array_filter(Expediente::todos(), static fn(array $d): bool => $d['ativo']));
    Http::json(200, [
        'diasAtendimento' => Expediente::diasAtivos(),
        'expediente' => array_values(Expediente::todos()),
        // menor "abre" e maior "fecha" entre os dias de atendimento (o painel usa como horário sugerido)
        'abre' => $ativos ? min(array_column($ativos, 'abre')) : cfg('abre'),
        'fecha' => $ativos ? max(array_column($ativos, 'fecha')) : cfg('fecha'),
        'antecedenciaCancelarHoras' => cfg('antecedenciaCancelarHoras'),
        'janelaDias' => cfg('janelaDias'),
        'whatsapp' => cfg('whatsapp'),
        'endereco' => cfg('endereco'),
        'hoje' => substr(Tempo::agora(), 0, 10),
        'agora' => Tempo::agora(),
    ]);
}

// ---------- Conta ----------
function rota_cadastro(array $m): void
{
    $b = Http::corpo();
    $nome = Http::texto($b['nome'] ?? '', 200);
    $email = Texto::minusculo(Http::texto($b['email'] ?? '', 300));
    $fone = preg_replace('/\D/', '', is_string($b['telefone'] ?? null) ? $b['telefone'] : '');
    $senha = $b['senha'] ?? null;

    if (Texto::tamanho($nome) < 3 || Texto::tamanho($nome) > 100) {
        Http::erro(400, 'Informe seu nome completo.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
        Http::erro(400, 'E-mail inválido.');
    }
    if (strlen($fone) < 10 || strlen($fone) > 11) {
        Http::erro(400, 'Telefone inválido. Use DDD + número.');
    }
    if (!is_string($senha) || strlen($senha) < 8) {
        Http::erro(400, 'A senha precisa ter pelo menos 8 caracteres.');
    }
    if (strlen($senha) > 72) {
        Http::erro(400, 'A senha pode ter no máximo 72 caracteres.');
    }

    if (DB::linha('SELECT 1 FROM usuarios WHERE email = ?', [$email])) {
        Http::erro(409, 'Este e-mail já está cadastrado. Tente entrar.');
    }
    try {
        DB::exec(
            'INSERT INTO usuarios (nome, email, telefone, senha_hash) VALUES (?, ?, ?, ?)',
            [$nome, $email, $fone, password_hash($senha, PASSWORD_BCRYPT)]
        );
    } catch (PDOException $e) {
        if (DB::ehDuplicado($e)) {
            Http::erro(409, 'Este e-mail já está cadastrado. Tente entrar.');
        }
        throw $e;
    }
    $id = DB::ultimoId();
    Auth::iniciarSessao($id, true);
    Http::json(201, ['usuario' => ['id' => $id, 'nome' => $nome, 'email' => $email, 'papel' => 'cliente']]);
}

function rota_login(array $m): void
{
    $b = Http::corpo();
    $email = Texto::minusculo(Http::texto($b['email'] ?? '', 300));
    $senha = is_string($b['senha'] ?? null) ? $b['senha'] : '';
    $lembrar = ($b['lembrar'] ?? true) !== false;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';

    if (Auth::loginBloqueado($ip, $email)) {
        Http::erro(429, 'Muitas tentativas. Aguarde alguns minutos e tente de novo.');
    }
    $u = DB::linha('SELECT * FROM usuarios WHERE email = ?', [$email]);
    if (!Auth::conferirSenha($u, $senha)) {
        Auth::registrarFalha($ip, $email);
        Http::erro(401, 'E-mail ou senha incorretos.');
    }
    Auth::limparFalhas($ip, $email);
    Auth::iniciarSessao((int) $u['id'], $lembrar);
    Http::json(200, ['usuario' => ['id' => (int) $u['id'], 'nome' => $u['nome'], 'email' => $u['email'], 'papel' => $u['papel']]]);
}

function rota_logout(array $m): void
{
    Auth::encerrarSessao();
    Http::json(200, ['ok' => true]);
}

function rota_eu(array $m): void
{
    Http::json(200, ['usuario' => Auth::usuario()]);
}

// ---------- Serviços e horários livres ----------
function rota_servicos(array $m): void
{
    Http::json(200, DB::linhas(
        'SELECT id, nome, descricao, duracao_min, preco_centavos, imagem_id FROM servicos WHERE ativo = 1 ORDER BY id'
    ));
}

function rota_horarios(array $m): void
{
    $data = $_GET['data'] ?? null;
    if (!Tempo::dataValida($data)) {
        Http::erro(400, 'Data inválida.');
    }
    $hoje = substr(Tempo::agora(), 0, 10);
    $limite = substr(Tempo::deMin(Tempo::paraMin($hoje . 'T00:00') + cfg('janelaDias') * 1440), 0, 10);
    if ($data < $hoje || $data > $limite) {
        Http::json(200, ['data' => $data, 'horarios' => []]);
    }

    $ignorar = 0;
    $agId = Http::inteiro($_GET['agendamento_id'] ?? null);
    if ($agId !== null && $agId !== 0) {
        // Remarcando: o próprio horário atual da pessoa conta como livre
        $u = Auth::exigirLogin();
        $ag = DB::linha(
            "SELECT id, duracao_min FROM agendamentos WHERE id = ? AND usuario_id = ? AND status = 'agendado'",
            [$agId, $u['id']]
        );
        if (!$ag) {
            Http::erro(404, 'Agendamento não encontrado.');
        }
        $duracao = (int) $ag['duracao_min'];
        $ignorar = (int) $ag['id'];
    } else {
        $s = DB::linha('SELECT duracao_min FROM servicos WHERE id = ? AND ativo = 1', [Http::inteiro($_GET['servico_id'] ?? null) ?? 0]);
        if (!$s) {
            Http::erro(400, 'Serviço inválido.');
        }
        $duracao = (int) $s['duracao_min'];
    }
    Http::json(200, ['data' => $data, 'horarios' => Disponibilidade::listarHorarios($data, $duracao, $ignorar)]);
}

// ---------- Alterar a própria senha (cliente ou Kemily) ----------
function rota_alterar_senha(array $m): void
{
    $u = Auth::exigirLogin();
    $b = Http::corpo();
    $atual = is_string($b['atual'] ?? null) ? $b['atual'] : '';
    $nova = $b['nova'] ?? null;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $chave = 'senha:' . $u['id'];

    if (!is_string($nova) || strlen($nova) < 8) {
        Http::erro(400, 'A nova senha precisa ter pelo menos 8 caracteres.');
    }
    if (strlen($nova) > 72) {
        Http::erro(400, 'A senha pode ter no máximo 72 caracteres.');
    }
    if (Auth::loginBloqueado($ip, $chave)) {
        Http::erro(429, 'Muitas tentativas. Aguarde alguns minutos e tente de novo.');
    }
    $dono = DB::linha('SELECT senha_hash FROM usuarios WHERE id = ?', [$u['id']]);
    if (!$dono || !password_verify($atual, $dono['senha_hash'])) {
        Auth::registrarFalha($ip, $chave);
        // 403 (e não 401): a pessoa continua logada, só errou a senha atual
        Http::erro(403, 'A senha atual está incorreta.');
    }
    Auth::limparFalhas($ip, $chave);
    DB::exec('UPDATE usuarios SET senha_hash = ? WHERE id = ?', [password_hash($nova, PASSWORD_BCRYPT), $u['id']]);
    Auth::encerrarOutrasSessoes((int) $u['id']); // quem tinha a senha antiga é desconectado
    Http::json(200, ['ok' => true]);
}
