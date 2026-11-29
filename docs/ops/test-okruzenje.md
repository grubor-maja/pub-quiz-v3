# Test okruženje (test.koznagde.rs)

Isti server kao produkcija, odvojena kopija: svoji kontejneri (`pubquiz-staging-*`), svoja baza,
portovi 8081/5174 samo na 127.0.0.1. Nema schedulera (Instagram sync ručno).
Nginx šalje `X-Robots-Tag: noindex` i `robots.txt` "Disallow: /".
Push na `dev` → GitHub Actions testovi → deploy na test.

## Inicijalno na serveru (jednom)

```bash
cd ~
git clone https://github.com/grubor-maja/pub-quiz-v3.git pub-quiz-v3-staging
cd pub-quiz-v3-staging
git checkout dev
cp ../pub-quiz-v3/pub-quiz-api/.env.prod pub-quiz-api/.env.staging   # pa izmeniti, vidi dole
nano .env            # DB_DATABASE, DB_USERNAME, DB_PASSWORD, DB_ROOT_PASSWORD (nove vrednosti)
docker compose -f docker-compose.staging.yml up -d --build
docker compose -f docker-compose.staging.yml exec backend php artisan key:generate --show   # vrednost u APP_KEY
docker compose -f docker-compose.staging.yml exec backend php artisan migrate --force --seed

sudo cp nginx/test.koznagde.conf /etc/nginx/conf.d/test.koznagde.rs.conf
sudo restorecon /etc/nginx/conf.d/test.koznagde.rs.conf    # Oracle Linux, SELinux
sudo nginx -t && sudo systemctl reload nginx
```

Bez certbota: HTTPS radi Cloudflare (DNS zapis `test` mora biti Proxied), isto kao za koznagde.rs.

Napomena: server je Oracle Linux 9, nginx configi su u `/etc/nginx/conf.d/`. U skriptama koje se
šalju preko `bash -s <<EOF` dodati `</dev/null` na `docker compose exec -T`, inače exec pojede
ostatak skripte sa stdin-a.

## Izmene u `pub-quiz-api/.env.staging` u odnosu na `.env.prod`

```
APP_ENV=staging
APP_KEY=                       novi, ne prod
APP_DEBUG=false
APP_URL=https://test.koznagde.rs
FRONTEND_URL=https://test.koznagde.rs
CORS_ALLOWED_ORIGINS=https://test.koznagde.rs
DB_HOST=mysql
DB_DATABASE / DB_USERNAME / DB_PASSWORD   iste kao u ~/pub-quiz-v3-staging/.env
MAIL_MAILER=log                mejlovi se ne šalju, samo se loguju
SYNC_API_KEY=                  novi, ne prod
```

Tajne (APIFY_TOKEN, GEMINI_API_KEY, SYNC_API_KEY, MAIL_PASSWORD, DISCORD_WEBHOOK_URL) se od sada
upisuju preko `scripts/secret.ps1 <IME> -Env staging`, vidi `docs/ops/tajne-i-deploy.md`.

## Kopija prod baze na test (po želji)

```bash
gunzip -c ~/backups/pubquiz-YYYY-MM-DD.sql.gz | \
  docker compose -f ~/pub-quiz-v3-staging/docker-compose.staging.yml exec -T mysql \
  mysql -u<staging user> -p<staging lozinka> <staging baza>
```
