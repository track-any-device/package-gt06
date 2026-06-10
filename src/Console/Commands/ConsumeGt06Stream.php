<?php

declare(strict_types=1);

namespace TrackAnyDevice\Gt06\Console\Commands;

use TrackAnyDevice\Core\Enums\DeviceStatus;
use TrackAnyDevice\Core\Enums\SignalSource;
use TrackAnyDevice\Core\Jobs\CheckBeatViolation;
use TrackAnyDevice\Core\Jobs\ProcessAlarmEvents;
use TrackAnyDevice\Core\Models\Device;
use TrackAnyDevice\Core\Models\DeviceType;
use TrackAnyDevice\Core\Providers\DeviceServiceProvider;
use TrackAnyDevice\Core\Services\SignalService;
use TrackAnyDevice\Gt06\Gt06Driver;
use Illuminate\Console\Command;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Consumes the gt06:telemetry Redis Stream published by the Go GT06 server.
 *
 * Every entry is dispatched to the device-type driver via DeviceServiceProvider::driverFor(),
 * normalised into a SignalObject, and persisted via SignalService.
 */
class ConsumeGt06Stream extends Command
{
    protected $signature = 'gt06:consume
                            {--stream=gt06:telemetry : Redis stream key}
                            {--group=laravel : Consumer group name}
                            {--consumer= : Unique consumer name (defaults to hostname)}
                            {--batch=50 : Messages to read per XREADGROUP call}
                            {--block=2000 : Block timeout ms when stream is empty}';

    protected $description = 'Consume GT06 telemetry from Redis Stream and write signals.';

    private bool $running = true;

    private ?int $gt06TypeId = null;

    private ?Connection $redis = null;

    public function __construct(private readonly SignalService $signalService)
    {
        parent::__construct();
    }

    private function redis(): Connection
    {
        return $this->redis ??= Redis::connection('gt06');
    }

    public function handle(): int
    {
        $stream   = $this->option('stream');
        $group    = $this->option('group');
        $consumer = $this->option('consumer') ?: gethostname();
        $batch    = (int) $this->option('batch');
        $block    = (int) $this->option('block');

        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, fn () => $this->running = false);
            pcntl_signal(SIGINT,  fn () => $this->running = false);
        }

        $this->ensureConsumerGroup($stream, $group);
        $this->info("GT06 stream consumer started — stream={$stream} group={$group} consumer={$consumer}");

        $this->processPending($stream, $group, $consumer, $batch);

        while ($this->running) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            foreach ($this->readGroup($stream, $group, $consumer, $batch, $block) as $id => $fields) {
                try {
                    $this->processEntry($fields);
                    $this->ack($stream, $group, $id);
                } catch (\Throwable $e) {
                    report($e);
                    $this->error("Entry {$id} failed: {$e->getMessage()}");
                }
            }
        }

        $this->info('GT06 stream consumer stopped.');

        return self::SUCCESS;
    }

    // ── Entry dispatch ───────────────────────────────────────────────────────

    private function processEntry(array $fields): void
    {
        $imei = $fields['imei'] ?? null;

        if (! $imei) {
            return;
        }

        match ($fields['event'] ?? null) {
            'device.login' => $this->handleLogin($imei, $fields),
            'location'     => $this->handleLocation($imei, $fields),
            default        => null,
        };
    }

    private function handleLogin(string $imei, array $fields): void
    {
        $device = Device::where('imei', $imei)->first();

        if ($device) {
            $device->forceFill(['last_seen_at' => $fields['login_at'] ?? now()->toIso8601String()])->save();
        } else {
            Device::create([
                'device_type_id' => $this->gt06TypeId(),
                'imei'           => $imei,
                'name'           => "GT06 {$imei}",
                'status'         => DeviceStatus::Registration,
                'notes'          => 'Auto-registered via GT06 TCP connection.',
                'metadata'       => ['protocol' => 'gt06'],
            ]);
        }

        Log::info('GT06 device login', ['imei' => $imei]);
    }

    private function handleLocation(string $imei, array $fields): void
    {
        $device = Device::with(['deviceType', 'driver'])->where('imei', $imei)->first();

        if (! $device) {
            Log::info('GT06 location skipped: no device matched imei', ['imei' => $imei]);
            return;
        }

        $approvedStatuses = [
            DeviceStatus::Available,
            DeviceStatus::Assigned,
            DeviceStatus::InService,
            DeviceStatus::Maintenance,
            DeviceStatus::InTransit,
        ];

        if (! in_array($device->status, $approvedStatuses)) {
            Log::info('GT06 location skipped: device pending admin approval', [
                'device_id' => $device->id,
                'imei'      => $imei,
                'status'    => $device->status->value,
            ]);
            return;
        }

        try {
            $driver = DeviceServiceProvider::driverFor($device->deviceType->slug);
            if ($driver->getStreamChannel() !== 'gt06') {
                $driver = app(Gt06Driver::class);
            }
        } catch (\Throwable) {
            $driver = app(Gt06Driver::class);
        }

        $signalObject = $driver->parseEventToSignal(
            array_merge($fields, ['source' => SignalSource::StreamGt06->value]),
            $device,
        );

        $this->signalService->record($signalObject, $device);

        if ($signalObject->hasLocation()) {
            CheckBeatViolation::dispatch($device->id, (float) $signalObject->latitude, (float) $signalObject->longitude);
        }

        ProcessAlarmEvents::dispatch(
            deviceId:     $device->id,
            latitude:     (float) ($signalObject->latitude ?? 0),
            longitude:    (float) ($signalObject->longitude ?? 0),
            speedKmh:     (float) ($signalObject->speed ?? 0),
            batteryLevel: $signalObject->batteryPercent,
            accOn:        (bool) ($signalObject->extra['acc_on'] ?? false),
            activeAlarms: $this->resolveActiveAlarms((int) ($fields['alarm_flags'] ?? 0)),
        );
    }

    private function resolveActiveAlarms(int $flags): array
    {
        $alarms = [];

        if ($flags & 0x01) {
            $alarms[] = 'sos';
        }
        if ($flags & 0x02) {
            $alarms[] = 'overspeed';
        }
        if ($flags & 0x04) {
            $alarms[] = 'power_cut';
        }
        if ($flags & 0x08) {
            $alarms[] = 'vibration';
        }

        return $alarms;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function gt06TypeId(): int
    {
        return $this->gt06TypeId ??= DeviceType::where('stream_channel', 'gt06')->value('id')
            ?? throw new \RuntimeException('No device type with stream_channel=gt06 found. Run: php artisan db:seed --class=DeviceTypeSeeder');
    }

    private function ensureConsumerGroup(string $stream, string $group): void
    {
        try {
            $this->redis()->xgroup('CREATE', $stream, $group, '0-0', true);
        } catch (\Exception $e) {
            if (! str_contains($e->getMessage(), 'BUSYGROUP')) {
                throw $e;
            }
        }
    }

    /** @return array<string, array<string, string>> */
    private function readGroup(string $stream, string $group, string $consumer, int $count, int $block): array
    {
        $results = $this->redis()->xreadgroup($group, $consumer, [$stream => '>'], $count, $block);

        return $this->normalizeResult($results, $stream);
    }

    private function processPending(string $stream, string $group, string $consumer, int $batch): void
    {
        $cursor = '0-0';
        do {
            $raw     = $this->redis()->xautoclaim($stream, $group, $consumer, 60_000, $cursor, $batch);
            $cursor  = is_array($raw) ? ($raw[0] ?? $raw['nextId'] ?? '0-0') : '0-0';
            $entries = is_array($raw) ? ($raw[1] ?? $raw['messages'] ?? []) : [];
            foreach ($entries as $id => $fields) {
                try {
                    $this->processEntry($fields);
                    $this->ack($stream, $group, $id);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        } while ($cursor !== '0-0');
    }

    private function ack(string $stream, string $group, string $id): void
    {
        $this->redis()->xack($stream, $group, [$id]);
    }

    private function normalizeResult(mixed $results, string $stream): array
    {
        if (! is_array($results)) {
            return [];
        }

        $entries = $results[$stream] ?? null;

        return is_array($entries) ? $entries : [];
    }
}
