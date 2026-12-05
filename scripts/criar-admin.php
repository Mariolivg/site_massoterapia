<?php
// Uso: docker compose exec app php scripts/criar-admin.php "Kemily Oliveira" email@exemplo.com minhasenha123
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

[$nome, $email, $senha] = array_pad(array_slice($argv, 1), 3, null);
if (!$nome || !$email || !$senha || strlen($senha) < 8) {
    fwrite(STDERR, "Uso: php scripts/criar-admin.php \"Nome\" email@exemplo.com senha-com-8-ou-mais-caracteres\n");
    exit(1);
}
$email = Texto::minusculo(trim($email));
$hash = password_hash($senha, PASSWORD_BCRYPT);
$existe = DB::linha('SELECT id FROM usuarios WHERE email = ?', [$email]);
if ($existe) {
    DB::exec("UPDATE usuarios SET papel = 'admin', senha_hash = ? WHERE id = ?", [$hash, $existe['id']]);
    echo "Conta já existia: agora é administradora e a senha foi atualizada.\n";
} else {
    DB::exec("INSERT INTO usuarios (nome, email, telefone, senha_hash, papel) VALUES (?, ?, '', ?, 'admin')", [trim($nome), $email, $hash]);
    echo "Conta de administradora criada.\n";
}
