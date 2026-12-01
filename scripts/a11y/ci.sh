#!/usr/bin/env bash
# EA-4: boots a throwaway copy (SQLite, InfoDot sign-in off, mail to an array), builds the fictional demo business
# (finance:demo-all, local-only data), adds one InfoDot-linked person, serves it and runs scripts/a11y/sweep.mjs.
# CI and local use; it never touches .env (settings are exported). Needs vendor/, node_modules/ and public/build.
set -euo pipefail
cd "$(dirname "$0")/../.."
WORK="$(mktemp -d)"; PORT="${A11Y_PORT:-8734}"; BASE="http://127.0.0.1:$PORT"
trap 'kill "${SERVER:-0}" 2>/dev/null || true; rm -rf "$WORK"' EXIT
[ -f public/build/manifest.json ] || { echo "run npm run build first" >&2; exit 1; }
: > "$WORK/a11y.sqlite"
export APP_ENV=local APP_DEBUG=false APP_URL="$BASE" APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" DB_CONNECTION=sqlite DB_DATABASE="$WORK/a11y.sqlite"
export SESSION_DRIVER=file CACHE_STORE=file QUEUE_CONNECTION=sync MAIL_MAILER=array DOTSSO_ENABLED=false ANTHROPIC_API_KEY='' LOG_CHANNEL=single LOG_LEVEL=warning
php artisan migrate --force -q
php artisan finance:demo-all > "$WORK/seed.log" 2>&1 || { cat "$WORK/seed.log"; exit 1; }
# One person who signed in through InfoDot: the profile page differs for them (no password, 2FA, sessions or delete).
php artisan tinker --execute='$u = new App\Models\User(["name" => "Sso Person", "email" => "sso@finance.test", "password" => Hash::make("sso-sweep-local")]); $u->forceFill(["email_verified_at" => now(), "infodot_user_uuid" => (string) Illuminate\Support\Str::uuid()])->save(); $t = App\Models\Team::forceCreate(["user_id" => $u->id, "name" => "Sso Team", "personal_team" => true]); $u->ownedTeams()->save($t); $u->switchTeam($t);' > /dev/null
# One record in the tax vault: the Documents tab answered 500 as soon as the vault held anything.
php artisan tinker --execute='$c = App\Support\Ledger\LedgerContext::company(App\Models\Team::query()->where("name", "like", "Fynbos%")->firstOrFail()); App\Support\Ledger\LedgerContext::run($c, fn () => App\Models\Tax\TaxDocument::query()->create($c->ownerAttributes() + ["category" => "vat_return_proof", "title" => "VAT201 acknowledgement", "period_label" => "Sep 2026 to Oct 2026", "document_date" => now()->toDateString(), "retention_until" => now()->addYears(5)->toDateString(), "retention_basis" => "Tax Administration Act, section 29"]));' > /dev/null
php artisan serve --port="$PORT" > "$WORK/serve.log" 2>&1 &
SERVER=$!
for _ in $(seq 1 60); do curl -fs -o /dev/null "$BASE/up" && break; sleep 1; done
curl -fs -o /dev/null "$BASE/up" || { cat "$WORK/serve.log"; exit 1; }
export CHROME_BIN="${CHROME_BIN:-}"
node scripts/a11y/sweep.mjs --base "$BASE" --email demo@finance.test --password demo-ledger-local --sso-email sso@finance.test --sso-password sso-sweep-local --max "${A11Y_MAX:-90}" ${A11Y_JSON:+--json "$A11Y_JSON"} ${A11Y_SHOTS:+--shots "$A11Y_SHOTS"}
