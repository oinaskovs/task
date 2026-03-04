# Event Loader

Pulls events from multiple remote sources into a single storage. Can run as several instances on different servers — they coordinate via Redis so nothing gets fetched twice.

## How it works

`EventLoader` loops forever over all registered sources. On each iteration per source:

1. Try to grab a Redis lock for that source. If someone else has it — skip, move on.
2. Wait out the rate limit if needed (200ms between requests to same source).
3. Fetch events in batches of 1000. Keeps going until there's nothing left.
4. Store whatever we got, release the lock.

If a fetch fails, it logs a warning and moves on to the next source. The lock has a 30s TTL so if a process dies mid-work, it won't block others forever.

## Project structure

```
src/
├── Contract/          Interfaces + Event value object
├── Loader/            EventLoader (the main thing)
└── Infrastructure/    RedisLockManager
```

## Tests

```bash
composer install
./vendor/bin/phpunit
```

## Key decisions

- **Lock per source, not global** — so two instances can work on different sources at the same time
- **Cursor read after lock** — otherwise two instances could read the same cursor and fetch duplicates
- **Rate limit in Redis** — respected across all instances, not just within one process
- **Multi-batch within lock** — drains a source fully before releasing so we don't keep re-acquiring when there's a backlog
- **Graceful shutdown** — `stop()` method if you want to wire up signal handling
