<?php
// Perfil da cliente: ver e alterar os próprios dados e as "informações importantes".
declare(strict_types=1);

function perfil_dados(int $id): array
{
    $u = DB::linha('SELECT id, nome, email, telefone, observacoes, papel FROM usuarios WHERE id = ?', [$id]);
    return [
        'id' => (int) $u['id'],
        'nome' => $u['nome'],
        'email' => $u['email'],
        'telefone' => $u['telefone'],
        'observacoes' => $u['observacoes'],
        'papel' => $u['papel'],
    ];
}

function rota_perfil(array $m): void
{
    $u = Auth::exigirLogin();
    Http::json(200, ['perfil' => perfil_dados((int) $u['id'])]);
}

function rota_atualizar_perfil(array $m): void
{
    $u = Auth::exigirLogin();
    $b = Http::corpo();
    $nome = Http::texto($b['nome'] ?? '', 200);
    $email = Texto::minusculo(Http::texto($b['email'] ?? '', 300));
    $fone = preg_replace('/\D/', '', is_string($b['telefone'] ?? null) ? $b['telefone'] : '');
    $obs = Http::texto($b['observacoes'] ?? '', 1000);

    if (Texto::tamanho($nome) < 3 || Texto::tamanho($nome) > 100) {
        Http::erro(400, 'Informe seu nome completo.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
        Http::erro(400, 'E-mail inválido.');
    }
    if (strlen($fone) < 10 || strlen($fone) > 11) {
        Http::erro(400, 'Telefone inválido. Use DDD + número.');
    }

    $atual = DB::linha('SELECT email, senha_hash FROM usuarios WHERE id = ?', [$u['id']]);
    if ($email !== $atual['email']) {
        // Trocar o e-mail muda como a pessoa entra: pede a senha atual (com o mesmo freio contra tentativas)
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $chave = 'perfil:' . $u['id'];
        if (Auth::loginBloqueado($ip, $chave)) {
            Http::erro(429, 'Muitas tentativas. Aguarde alguns minutos e tente de novo.');
        }
        $senha = is_string($b['senha_atual'] ?? null) ? $b['senha_atual'] : '';
        if (!password_verify($senha, $atual['senha_hash'])) {
            Auth::registrarFalha($ip, $chave);
            Http::erro(403, 'Para trocar o e-mail, informe sua senha atual corretamente.');
        }
        Auth::limparFalhas($ip, $chave);
        if (DB::linha('SELECT 1 FROM usuarios WHERE email = ? AND id <> ?', [$email, $u['id']])) {
            Http::erro(409, 'Este e-mail já está sendo usado por outra conta.');
        }
    }

    try {
        DB::exec(
            'UPDATE usuarios SET nome = ?, email = ?, telefone = ?, observacoes = ? WHERE id = ?',
            [$nome, $email, $fone, $obs, $u['id']]
        );
    } catch (PDOException $e) {
        if (DB::ehDuplicado($e)) {
            Http::erro(409, 'Este e-mail já está sendo usado por outra conta.');
        }
        throw $e;
    }
    Http::json(200, ['perfil' => perfil_dados((int) $u['id'])]);
}
