# Ops alati (ops.koznagde.rs)

Baza i logovi iz browsera, iza Cloudflare Access-a (aplikacija "koznagde ops", ista politika kao
test). DNS zapis `ops` je Proxied.

| Adresa | Alat | |
|---|---|---|
| ops.koznagde.rs/db/ | Adminer | PROD: server `pubquiz-mysql`, korisnik `ops_readonly` (samo SELECT). TEST: server `pubquiz-staging-mysql`, staging korisnik iz `~/pub-quiz-v3-staging/.env` |
| ops.koznagde.rs/logs/ | Dozzle | logovi svih kontejnera, samo čitanje |

Na serveru: `~/pub-quiz-ops` (odvojeno od git checkout-a), portovi 8090/8091 samo na 127.0.0.1.
Test i ops primaju samo Cloudflare adrese (`/etc/nginx/cloudflare-only.inc`, iz
`nginx/cloudflare-only.inc`), pa se Access ne može zaobići direktnim zahtevom na IP.
Osvežavanje spiska: `sh nginx/update-cloudflare-ips.sh`.

```bash
cd ~/pub-quiz-ops && docker compose -f docker-compose.ops.yml up -d
cat ~/pub-quiz-ops/credentials.txt      # lozinka za ops_readonly
```

Izvor: `docker-compose.ops.yml` i `nginx/ops.koznagde.conf` u repou; posle izmene ih iskopirati u
`~/pub-quiz-ops` i `/etc/nginx/conf.d/ops.koznagde.rs.conf`.

## Inicijalni produkcijski deploy (jednom)

```bash
cd ~
git clone https://github.com/grubor-maja/pub-quiz-v3.git
cd pub-quiz-v3
# Kreirati pub-quiz-api/.env.prod sa pravim vrednostima
# Kreirati .env sa DB_ varijablama za docker-compose.prod.yml
docker compose -f docker-compose.prod.yml up -d --build
```
Svaki sledeći deploy ide automatski kroz GitHub Actions (`docs/ops/tajne-i-deploy.md`).
