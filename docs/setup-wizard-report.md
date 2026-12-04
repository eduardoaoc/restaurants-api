# Assistente de configuração inicial — backend

Data: 2026-12-04. **Sem commit, push ou deploy.** Nenhuma migration aplicada no banco habitual (`laravel`); todas as
validações usaram o banco `testing` (PHPUnit) e um banco dedicado `aforo_setup_qa` (navegador real).
Contraparte no frontend: `restaurants-web/docs/setup-wizard.md`.

## Decisão de produto registrada

O layout 3D é **um piso único 20×16 m sem noção de área**; a esplanada da cena é cenário (o editor recusa mesas fora do
piso). Decisão do usuário: **Interior e Terraza viram zonas reais** (mesas reais + QR); **só as mesas do Interior entram no
layout 3D**. As da Terraza são mesas operacionais sem posição 3D e aparecem como "fora da cena" (`tablesOutsideScene`, já
suportado pelo dashboard). Nenhum contrato do layout nem a cena foram alterados.

## O que foi reaproveitado (nada duplicado)

| Existente | Uso |
|---|---|
| `floors`, `zones`, `tables` (+ `public_token` / QR) | O assistente cria linhas reais nessas tabelas; o QR é o `Table::generateUniquePublicToken()` de sempre |
| `ReplaceRestaurantFloorLayoutAction` | Grava o documento 3D (revisão otimista, auditoria, evento `floor_plan.updated`) dentro da mesma transação |
| `RestaurantPolicy::manageFloorPlan` + `RestaurantScope` | Autorização e escopo (404 fora do escopo, 403 sem permissão) |
| `RestaurantOperationalLock::shared` | Primeiro lock da transação, como os demais escritores |
| `AuditLogger` | Dois eventos novos: `setup_wizard.applied`, `setup_wizard.completed` |
| `/staff/invitations` (+ resend/revoke) | **Convites da equipe não têm endpoint novo**: o assistente usa o fluxo seguro existente |
| Renderização de erro de domínio `{error:{code,message}}` | `SetupWizardException` registrada em `bootstrap/app.php` |

## Mudanças

**Novos**
- `database/migrations/2026_12_04_000001_create_restaurant_setup_wizards_table.php`
- `app/Models/RestaurantSetupWizard.php`
- `app/Actions/SetupWizard/{SaveSetupWizardDraftAction,ApplySetupWizardAction,CompleteSetupWizardAction}.php`
- `app/Exceptions/SetupWizard/SetupWizardException.php`
- `app/Http/Controllers/Api/V1/SetupWizardController.php`
- `app/Http/Requests/Api/V1/SetupWizard/{UpdateSetupWizardRequest,ApplySetupWizardRequest}.php`
- `tests/Feature/SetupWizard/{SetupWizardTest,SetupWizardConcurrencyTest}.php`, `tests/Support/setup-wizard-apply-worker.php`

**Alterados (aditivos)**: `routes/api.php` (4 rotas), `app/Models/AuditLog.php` (2 constantes + lista), `bootstrap/app.php` (1 renderer).
Nenhum contrato existente mudou.

## Migration necessária

`2026_12_04_000001_create_restaurant_setup_wizards_table`: uma linha por restaurante (`restaurant_id` único, FK cascade),
`status` (`draft|applied|completed`), `step`, `revision`, `answers` jsonb (**só rascunho**), `applied_plan_hash`,
`applied_result` jsonb, `applied_at`, `completed_at`, `updated_by_user_id`. **Não aplicada no banco habitual.**

## Contrato (`/api/v1/restaurants/{restaurant}/setup-wizard`, todas com `manageFloorPlan`)

| Rota | O que salva |
|---|---|
| `GET` | Nada. Devolve `{wizard, existing:{zones,tables,layout_tables,layout_revision}}` (estado virtual vazio se nunca salvo) |
| `PUT` | **Só o rascunho** (respostas + passo), com `expected_revision`. Não cria zona, mesa nem layout. Depois de aplicado, espaços/grupos ficam congelados (só passo e cartões de equipe mudam) |
| `POST /apply` | **A única ação que cria**: zonas, mesas reais (com QR) e entradas do layout, numa transação. Idempotente |
| `POST /complete` | Fecha o assistente (idempotente). Não abre o dia nem escolhe fundo de caixa |

Apply: `{mode: initial|add, expected_layout_revision, floor, spaces[{key,name}], tables[{space,seats,shape,rotation,position|null}]}`.
Interior exige `position`; Terraza exige `position: null`. Limites espelhados do domínio: 1–20 lugares (`MAX_SEATS` do layout 3D),
≤200 mesas, ≤50 mesas por grupo, nomes ≤60 e distintos.

Garantias do apply: linha do assistente reivindicada no início (`insertOrIgnore` → duas chamadas simultâneas serializam);
`status` já `applied` com o mesmo hash → **200 com o resultado guardado** (nada criado); plano diferente → `409
SETUP_WIZARD_ALREADY_APPLIED`; `initial` num restaurante com zonas/mesas/layout → `409 SETUP_EXISTING_CONFIGURATION`
(nada alterado); `add` só acrescenta (zonas reaproveitadas por nome, layout existente preservado e estendido sob
`expected_revision`); conflito de revisão do layout → `409` com rollback total. Numeração = menores inteiros livres (união
de `tables.number` e do layout), **nunca MAX+1**, igual na linha da mesa e na entrada do layout. Não abre sessão nem marca
mesa ocupada.

## Evidências

- `scripts/test-sail.sh tests/Feature/SetupWizard`: **20 testes, 148 asserções, OK** (inclui concorrência com processo
  independente que realmente esperou no PostgreSQL e terminou em replay).
- Regressão: `AuditLog` 56, `FloorLayout` 44, `FloorPlan` 14, `Zone` 18, `Table` 83 — todos OK.
- Pint limpo nos arquivos novos/alterados (`bootstrap/app.php` já tinha avisos de estilo anteriores, não tocados).
- Banco isolado `aforo_setup_qa` + navegador real (ver frontend): exemplo 5×4 + 2×8 Interior + 3×2 Terraza = **10 mesas, 42
  lugares, 2 zonas, 1 piso, layout rev 1 com 7 mesas, 0 sessões**; duplo clique não duplicou; mesas 1–10; 7/7 entradas do
  layout ligadas a mesa real com mesmo número e lugares; 0 mesas da Terraza no layout; tokens QR distintos 10/10.
- Restaurante já configurado (modo `add`): mesas 1–2 preservadas, novas 3–4 em zona nova, layout criado só com as novas.
- Autorização: garçom 403 (GET/PUT/complete), outra organização 404, ambos sem vazamento.
- Convite com falha de transporte (SMTP inválido): `201`, `delivery.status = failed`; reenvio sobre o mesmo convite; um
  convite pendente existente é **adotado**, nunca duplicado (1 convite por e-mail no banco).

## Pendências

1. **OpenAPI não regenerado**: `storage/api-docs` não é gravável (pasta de `root`). Rodar
   `docker compose exec -u sail laravel.test php artisan l5-swagger:generate` com permissão ajustada. Os atributos `OA\` já estão no controller.
2. A validação do corpo (FormRequest) corre antes da autorização: um corpo inválido devolve 422 mesmo a quem seria 403/404
   (não revela existência de recurso; é o mesmo padrão de outros endpoints). Com corpo válido, 403/404 foram verificados.
3. O servidor valida limites/bordas, **não colisão** entre posições (igual ao `PUT floor-layout` existente); a ausência de
   sobreposição é garantida pelo algoritmo do cliente (`findFreePosition`).
4. A numeração segue a regra do editor; como `tables.number` não é único no banco, uma criação manual simultânea de mesa
   poderia repetir um número (risco preexistente do domínio, não introduzido aqui).
5. Textos fixos no backend: piso `Salón` e nome `Mesa N` (ambos editáveis depois no editor/Mesas).
6. `bootstrap/app.php`: avisos Pint preexistentes (não corrigidos de propósito).

## Revisar localmente (sem tocar no banco habitual)

Banco e API dedicados (não usar `php artisan serve` sem `--no-reload`: ele **descarta** as variáveis de ambiente e acabaria no
banco habitual):

```bash
cd restaurants-api
docker compose exec -T pgsql sh -c 'psql -U "$POSTGRES_USER" -d postgres -c "CREATE DATABASE aforo_setup_qa"'
QA="-e DB_DATABASE=aforo_setup_qa -e QUEUE_CONNECTION=sync -e MAIL_MAILER=log -e BROADCAST_CONNECTION=null -e CACHE_STORE=array \
 -e SESSION_DRIVER=file -e APP_ENV=local -e CORS_ALLOWED_ORIGINS=http://127.0.0.1:5190 -e SANCTUM_STATEFUL_DOMAINS=127.0.0.1:5190 \
 -e APP_URL=http://127.0.0.1:8090 -e LARAVEL_STORAGE_PATH=/tmp/aforo-qa-storage -e LOG_CHANNEL=stderr -e WWWUSER=1000 -e WWWGROUP=1000"
docker compose run --rm --no-deps -T $QA laravel.test bash -c 'mkdir -p /tmp/aforo-qa-storage/{app,framework/{cache,sessions,views},logs}; \
  php artisan migrate --force; for s in RoleSeeder PermissionSeeder RolePermissionSeeder; do php artisan db:seed --class=$s --force; done'
# criar org + dono + restaurante vazio via tinker (Organization/Restaurant factories, role "owner"), depois:
docker compose run -d --no-deps --name aforo-qa-api -p 127.0.0.1:8090:8090 $QA laravel.test \
  bash -c 'php artisan serve --no-reload --host=0.0.0.0 --port=8090'
cd ../restaurants-web && VITE_API_URL=http://127.0.0.1:8090 npx vite --mode development --host 127.0.0.1 --port 5190
```
Abrir `http://127.0.0.1:5190` (host `127.0.0.1`, para não misturar cookies com o app em `localhost`). Para limpar:
`docker rm -f aforo-qa-api` e `DROP DATABASE aforo_setup_qa`.
