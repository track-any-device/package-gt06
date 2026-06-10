# package-gt06 — AI Instructions

This is the **GT06/Concox protocol package** for the Track Any Device platform.
Packagist: `track-any-device/gt06` | Namespace: `TrackAnyDevice\Gt06\`

This package is the PHP side of the GT06 pipeline. The Go server (`server-gt06`) handles
the raw TCP connection and publishes decoded frames to a Redis Stream. This package consumes
that stream, translates frames into platform signals, and dispatches commands back to the
Go server via Redis pub/sub.

Read this file before making any change.

---

## Platform-Wide Rules

**Cross-repo changes: file a GitHub issue first.**
If a task here requires a change in another package or server app — stop. Open a GitHub issue
in the target repository. Reference that issue number in your commit message.

**Release order: packages before server apps.**
`package-core → package-gt06 → server apps (app, server-tenant, etc.)`
Changes to the Redis Stream schema must be coordinated with `server-gt06` via a cross-repo issue.

**Database layer lives in `package-core` only.**
No migrations or model classes here.

---

## Rule 1 — Plan before implementing

Before writing any code, ask clarifying questions. Present a plan and get explicit agreement.

---

## Pipeline Architecture

```
Device (TCP) → server-gt06 (Go, :7019)
  → binary frame decode (CRC16-IBM, 0x78/0x79 framing)
  → Redis Stream XADD gt06:telemetry (Redis DB 1)
      {event, imei, latitude, longitude, speed, direction,
       gps_fixed, acc_on, alarm_flags, timestamp, published_at}
  → php artisan gt06:consume
  → ConsumeGt06Stream → Gt06Driver → SignalObject
  → SignalService::record() (package-core)

Outbound commands:
  DeviceCommandService (package-core)
  → Redis PUBLISH gt06:cmd:{imei} {command_json}
  → server-gt06 reads → encodes binary GT06 frame → TCP socket write
```

---

## Redis Connection

The consumer connects via `Redis::connection('gt06')`. Add this to `config/database.php`:

```php
'gt06' => [
    'host'     => env('REDIS_HOST', 'redis'),
    'port'     => env('REDIS_PORT', 6379),
    'password' => env('REDIS_PASSWORD'),
    'database' => env('REDIS_GT06_DB', 1),
],
```

---

## Stream Entry Fields

| Field | Type | Description |
|---|---|---|
| `event` | string | `location` or `device.login` |
| `imei` | string | 15-digit device IMEI |
| `latitude` | float string | Decimal degrees, positive = North |
| `longitude` | float string | Decimal degrees, positive = East |
| `speed` | float string | km/h |
| `direction` | int string | Degrees (0–359) |
| `gps_fixed` | `"1"` / `"0"` | GPS satellite lock |
| `acc_on` | `"true"` / `"false"` | Ignition/ACC state |
| `alarm_flags` | int string | Bitmask: 0x01=SOS, 0x02=overspeed, 0x04=power_cut, 0x08=vibration |
| `timestamp` | RFC3339 | Device-reported time (UTC) |
| `published_at` | RFC3339 | Server publish time (UTC) |

`device.login` entries additionally include `addr` (remote IP:port) and `login_at`.

---

## Device Identity

GT06 identifies devices by **IMEI** (not phone number). The `devices.imei` column is the
lookup key. There is no `gsm_number` in the GT06 stream.

---

## Rule 2 — Never write to device tables directly

All signal persistence goes through `SignalService::record()` from `package-core`.

---

## Rule 3 — Redis Stream key is a shared contract with `server-gt06`

Stream key: `gt06:telemetry` | Command channel: `gt06:cmd:{imei}`
Never rename without a cross-repo issue against `server-gt06`.

---

## Versioning

Tags are created automatically on merge to `main`. Default bump is `patch`.
