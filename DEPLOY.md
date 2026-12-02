# Publicar a Auditoria Unimed na Hostinger

Testado em 02/12/2026 numa instalação limpa (produção, MySQL/MariaDB, caches ligados). **Não testado na própria Hostinger.**

## Antes de criar o site

- **PHP 8.4.1 ou mais novo** (hPanel > Avançado > Configuração do PHP). Com 8.3 ou menos o `composer install` falha.
- Extensões: `pdo_mysql`, `mbstring`, `dom`, `fileinfo`, `openssl`, `zlib` (esta é a da leitura do PDF).
- Opções do PHP: `max_file_uploads` 50, `upload_max_filesize` 64M, `post_max_size` 128M, `memory_limit` 256M,
  `max_execution_time` 300. Com os padrões (20 arquivos, poucos MB) o sistema avisa e pede para enviar em partes.
- Repositório Git **privado**. O `.gitignore` já deixa de fora `.env`, o banco SQLite local e `storage/` (arquivos
  enviados, que têm dados de pacientes). Nunca versionar exportações do Klingo, rastreabilidade ou demonstrativo.
- Banco MySQL próprio (não usar o da plataforma) e um domínio ou subdomínio com **HTTPS**.

## `.env` de produção

```
APP_NAME="Auditoria Unimed"
APP_ENV=production
APP_DEBUG=false
APP_KEY=                      # preenchido por "php artisan key:generate"
APP_URL=https://SEU-ENDERECO
APP_LOCALE=pt_BR
APP_TIMEZONE=America/Fortaleza

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=...
DB_USERNAME=...
DB_PASSWORD=...

SESSION_DRIVER=file
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true
CACHE_STORE=file
QUEUE_CONNECTION=sync
FILESYSTEM_DISK=local
```

`APP_DEBUG=false` é obrigatório: ligado, um erro mostra dados do sistema na tela. Não defina `AUDITORIA_USER_*`.

**A raiz do site tem de apontar para a pasta `public/`.** Se apontar para a pasta do projeto, o `.env` e os arquivos
enviados ficam alcançáveis pela web.

## Primeira instalação (por SSH, na pasta do projeto)

```
composer install --no-dev --optimize-autoloader
npm install
npm run build
php artisan key:generate
php artisan migrate --force
php artisan db:seed --class=ReferenciaSeeder --force
php artisan auditoria:usuario seu@email.com --papel=admin
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Os usuários da gerência são criados depois em Configurações > Usuários (papel «gerência»).

## Cada atualização

```
git pull
composer install --no-dev --optimize-autoloader
npm run build
php artisan migrate --force
php artisan db:seed --class=ReferenciaSeeder --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

## Conferir depois de publicar

1. `https://SEU-ENDERECO/.env` deve dar **404** (se mostrar o conteúdo, a raiz está errada: tire o site do ar).
2. Entrar, abrir as etapas 1, 2 e 3 vazias.
3. Importar um dia de rastreabilidade e um arquivo do Klingo, executar a conferência.
4. Importar um demonstrativo em PDF, abrir a etapa 2 e a etapa 3; depois o `.xls` do mesmo mês.

## O banco começa vazio

Os dados do computador não vão junto. A gerência precisa importar pela tela:

- Klingo e rastreabilidade (etapa 1), depois **executar a conferência** da competência.
- Demonstrativo da Unimed (etapa 2): **PDF** (traz também os recursos pagos) ou `.xls` (traz o profissional, que o PDF
  não tem). Enviar os dois é o melhor: primeiro o PDF, depois o `.xls`.
- Para os recursos ligarem à glosa original, importar também o demonstrativo do mês da glosa (para os de 09/2026, o de
  03/2026).

## Pendências conhecidas

- Não há tela para apagar uma importação errada. A versão mais nova passa a valer; no Klingo, desmarque a antiga ao
  executar.
- Não há cópia de segurança automática: ligue o backup do banco e dos arquivos na Hostinger.
- O calendário da Unimed cadastrado vai até a competência 12/2026. Depois disso as datas saem da regra (21 a 20), e a
  tela pede conferência. Cadastrar o calendário de 2027 quando sair.
- Todo usuário (admin ou gerência) vê tudo, importa arquivos e edita as janelas de faturamento, que definem o período
  da competência.
