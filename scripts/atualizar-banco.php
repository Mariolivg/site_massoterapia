<?php
// Atualiza um banco que já existia (sem apagar nada) para a versão nova do site.
// Uso: docker compose exec app php scripts/atualizar-banco.php
// (O site também faz isso sozinho na primeira vez que precisar; rodar à mão é só para conferir.)
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$feito = Migracao::aplicar();
echo $feito ? ("Atualizado:\n - " . implode("\n - ", $feito) . "\n") : "O banco já está em dia. Nada a fazer.\n";
