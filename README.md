# RedXerecista Sports Server (PHP)

Backend de scraping y caché persistente para datos de fútbol. Sustituye al servidor Node de `../server` para el hosting compartido de [redxerecista.es](https://www.redxerecista.es/).

## Requisitos

- PHP **8.2+** en código; para seguridad del runtime usa al menos **8.5.13 / 8.4.28 / 8.3.37 / 8.2.36** (o **8.6.0+**). Evita 8.5.12 y anteriores por RCE de oct–nov 2026 (PHP2Shell y siguientes).
- Extensiones: `curl`, `json`, `mbstring` (recomendado: `intl`)
- Crontab (cPanel u equivalente)
- Subdominio apuntando al document root `public/` (recomendado: `https://sports.redxerecista.es`)

## Fuentes

- **RFAF VisCalendario** — calendario, resultados y clasificación (fuente habitual)
- **RFAF CmpJornada** — solo el **día de la jornada**, cada hora desde el kickoff del Xerez hasta obtener marcador final (o hasta medianoche Madrid); al cerrarse la jornada con resultado, no se vuelve a consultar
- **La Preferente** — escudos (`#filaEscudos`)
- **BeSoccer** — pichichi y jugadores destacados (goleador, asistente, sancionado, minutos)

## Principios

- Scraping **fuera** de la app móvil
- Caché persistente en `data/cache/sports-cache.json`
- Escudos/fotos en `data/assets/`
- Cron cada **hora** (`tick.php`): scrape completo cada **12 h** (cada **4 h** en día de partido del Xerez) + CmpJornada en vivo (máx. 1 h) + jobs post-partido
- El job post-partido sigue pendiente aunque ya exista el marcador: a kickoff + duración + 2 h se vuelve a scrapear BeSoccer para actualizar jugadores destacados
- Actualizaciones atómicas: un scrape inválido no pisa la última caché válida

## Despliegue en redxerecista.es

1. Sube `server-php/` al hosting (fuera del document root de WordPress).
2. Crea el subdominio `sports.redxerecista.es` con document root = carpeta `public/`.
3. Copia `config.local.php.example` → `config.local.php` y define al menos:
   - `SPORTS_PUBLIC_BASE_URL=https://sports.redxerecista.es`
   - `SPORTS_SCRAPE_SECRET` (token largo aleatorio)
4. Asegura permisos de escritura en `data/cache` y `data/assets`.
   Los escudos del grupo van versionados en `data/assets/badges/` (+ `catalog.json`).
   Si La Preferente responde 403 desde el VPS, el scrape RFAF sigue y reutiliza ese catálogo.
5. Primer volcado:

```bash
php /ruta/absoluta/server-php/bin/scrape.php
```

6. Crontab (Europe/Madrid) — un solo job:

```cron
0 * * * * /usr/bin/php /ruta/absoluta/server-php/bin/tick.php >/dev/null 2>&1
```

`tick.php` decide solo cuándo hace falta el scrape completo:
- **12 h** en días normales (`SPORTS_SCRAPE_INTERVAL_HOURS`)
- **4 h** el día de partido del Xerez (`SPORTS_SCRAPE_INTERVAL_MATCHDAY_HOURS`)
- además: overlay CmpJornada en vivo + jobs post-partido

Scrape manual puntual: `php bin/scrape.php`

## API

| Método | Ruta | Descripción |
|---|---|---|
| `GET` | `/health` | Estado |
| `GET` | `/api/sports/match-center?jornada=` | Centro de partidos cacheado |
| `GET` | `/api/sports/metadata` | Metadatos de scraping |
| `GET` | `/api/sports/jornadas` | Jornadas en caché |
| `GET` | `/api/sports/badges` | Mapa de escudos locales |
| `GET` | `/assets/badges/:file` | Imagen de escudo |
| `GET` | `/assets/players/:file` | Foto de jugador |
| `POST` | `/api/sports/scrape` | Forzar scrape (`X-Sports-Scrape-Token`) |
| `GET` | `/api/media/youtube-live` | ¿Está en directo @RedXerecista? (TTL 60s) |
| `GET` | `/api/media/youtube-shorts` | Shorts del canal (TTL 1h) |
| `GET` | `/api/media/youtube-upcoming` | Próxima emisión programada (TTL 12h) |
| `GET` | `/api/media/youtube-feed?channel=rx\|club` | Feed Atom YouTube (TTL 1h) |
| `GET` | `/api/media/ivoox-feed` | Tertulias iVoox (TTL 1h) |

Los endpoints `/api/media/*` evitan un proxy abierto `?url=`: la app web/nativa consume JSON listo. En local, Metro `/api/lpf-proxy` sigue como fallback de desarrollo si no hay `EXPO_PUBLIC_SPORTS_API_BASE_URL`.

Ejemplo de scrape manual:

```bash
curl -X POST https://sports.redxerecista.es/api/sports/scrape \
  -H "X-Sports-Scrape-Token: TU_SECRET"
```

## App móvil

En `.env` de la app:

```bash
EXPO_PUBLIC_SPORTS_API_BASE_URL=https://sports.redxerecista.es
```

## Desarrollo local

```bash
cd server-php
cp config.local.php.example config.local.php
# Ajusta SPORTS_PUBLIC_BASE_URL=http://127.0.0.1:8787
php -S 127.0.0.1:8787 -t public
php bin/scrape.php

# Cron local (macOS/Linux) — mismo tick que producción:
# 0 * * * * cd "/ruta/RedXerecista/server-php" && /usr/bin/php bin/tick.php >> data/cache/tick.log 2>&1
```

## Nota sobre el servidor Node

`../server` (Node/TypeScript) se mantiene temporalmente como referencia. El runtime de producción previsto es este PHP plano.
