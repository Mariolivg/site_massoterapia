<?php
// Usado só pelos testes: faz o servidor embutido do PHP se comportar como o Apache
// (tudo que começa com /api/ vai para o roteador da API; o resto são arquivos normais).
$caminho = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (str_starts_with($caminho, '/api/')) {
    $pasta = is_dir(__DIR__ . '/../html') ? 'html' : 'public';
    require __DIR__ . '/../' . $pasta . '/api/index.php';
    return true;
}
return false;
