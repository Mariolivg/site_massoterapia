# Toque & Equilibrium

Site de massoterapia da Kemily Oliveira, com agendamento online. Projeto integrador de Programação para Internet.

PHP 8.2 (API em JSON) + HTML/JavaScript + Bootstrap + MySQL, rodando com Docker.

## Como rodar

```
cp .env.example .env
docker compose up -d --build
```

O site abre em http://localhost:8080 (o MySQL leva uns 30 segundos para criar as tabelas na primeira vez).

## Conta da Kemily (painel)

```
docker compose exec app php scripts/criar-admin.php "Kemily Oliveira" email@exemplo.com senha-com-8-ou-mais
```

Depois é só entrar em http://localhost:8080/telalogin.html.

## Testes

```
docker compose exec app php tests/teste.php
```

## Cópia de segurança do banco

```
sh scripts/backup.sh
```
