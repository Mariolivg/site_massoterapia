<?php
// Porta de entrada da API: o Apache manda para cá tudo que começa com /api/
// (veja docker/apache.conf) e este arquivo escolhe qual função atende cada rota.
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../../src/rotas/publico.php';
require __DIR__ . '/../../src/rotas/perfil.php';
require __DIR__ . '/../../src/rotas/site.php';
require __DIR__ . '/../../src/rotas/agendamentos.php';
require __DIR__ . '/../../src/rotas/admin.php';

// [método, padrão do endereço, função]
$rotas = [
    ['GET',    '#^/config$#',                              'rota_config'],
    ['GET',    '#^/site$#',                                'rota_site'],
    ['GET',    '#^/imagem/(\d+)$#',                        'rota_imagem'],
    ['POST',   '#^/cadastro$#',                            'rota_cadastro'],
    ['POST',   '#^/login$#',                               'rota_login'],
    ['POST',   '#^/logout$#',                              'rota_logout'],
    ['GET',    '#^/eu$#',                                  'rota_eu'],
    ['GET',    '#^/servicos$#',                            'rota_servicos'],
    ['GET',    '#^/horarios$#',                            'rota_horarios'],
    ['POST',   '#^/senha$#',                               'rota_alterar_senha'],
    ['GET',    '#^/perfil$#',                              'rota_perfil'],
    ['PUT',    '#^/perfil$#',                              'rota_atualizar_perfil'],

    ['GET',    '#^/agendamentos/meus$#',                   'rota_meus_agendamentos'],
    ['POST',   '#^/agendamentos$#',                        'rota_criar_agendamento'],
    ['POST',   '#^/agendamentos/(\d+)/cancelar$#',         'rota_cancelar_agendamento'],
    ['POST',   '#^/agendamentos/(\d+)/remarcar$#',         'rota_remarcar_agendamento'],

    ['GET',    '#^/admin/agenda$#',                        'rota_admin_agenda'],
    ['POST',   '#^/admin/agendamentos$#',                  'rota_admin_criar_agendamento'],
    ['POST',   '#^/admin/agendamentos/(\d+)/concluir$#',   'rota_admin_concluir'],
    ['POST',   '#^/admin/agendamentos/(\d+)/cancelar$#',   'rota_admin_cancelar'],
    ['POST',   '#^/admin/agendamentos/(\d+)/remarcar$#',   'rota_admin_remarcar'],
    ['GET',    '#^/admin/clientes$#',                      'rota_admin_clientes'],
    ['POST',   '#^/admin/clientes/(\d+)/redefinir-senha$#', 'rota_admin_redefinir_senha'],
    ['GET',    '#^/admin/lembretes$#',                     'rota_admin_lembretes'],
    ['POST',   '#^/admin/agendamentos/(\d+)/lembrete$#',   'rota_admin_marcar_lembrete'],
    ['GET',    '#^/admin/resumo$#',                        'rota_admin_resumo'],
    ['GET',    '#^/admin/bloqueios$#',                     'rota_admin_listar_bloqueios'],
    ['POST',   '#^/admin/bloqueios$#',                     'rota_admin_criar_bloqueio'],
    ['DELETE', '#^/admin/bloqueios/(\d+)$#',               'rota_admin_remover_bloqueio'],
    ['GET',    '#^/admin/expediente$#',                    'rota_admin_ver_expediente'],
    ['PUT',    '#^/admin/expediente$#',                    'rota_admin_salvar_expediente'],
    ['GET',    '#^/admin/servicos$#',                      'rota_admin_listar_servicos'],
    ['POST',   '#^/admin/servicos$#',                      'rota_admin_criar_servico'],
    ['PUT',    '#^/admin/servicos/(\d+)$#',                'rota_admin_atualizar_servico'],
    ['PUT',    '#^/admin/servicos/(\d+)/imagem$#',        'rota_admin_servico_imagem'],
    ['POST',   '#^/admin/imagens$#',                       'rota_admin_enviar_imagem'],
    ['GET',    '#^/admin/site$#',                          'rota_admin_ver_site'],
    ['PUT',    '#^/admin/sobre$#',                         'rota_admin_salvar_sobre'],
    ['PUT',    '#^/admin/ferias$#',                        'rota_admin_salvar_ferias'],
];

try {
    $caminho = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $caminho = preg_replace('#^/api#', '', $caminho);
    $caminho = '/' . trim($caminho, '/');
    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    Migracao::garantir(); // atualiza sozinho um banco de versão antiga (1 consulta barata)

    foreach ($rotas as [$m, $padrao, $funcao]) {
        if ($m === $metodo && preg_match($padrao, $caminho, $achou)) {
            $funcao($achou);
            exit;
        }
    }
    Http::erro(404, 'Rota não encontrada.');
} catch (Throwable $e) {
    error_log('[api] ' . get_class($e) . ': ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine());
    Http::erro(500, 'Erro interno. Tente novamente.');
}
