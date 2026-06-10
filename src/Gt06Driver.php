<?php

declare(strict_types=1);

namespace TrackAnyDevice\Gt06;

use Carbon\CarbonImmutable;
use TrackAnyDevice\Core\Enums\SignalEventType;
use TrackAnyDevice\Core\Enums\SignalSource;
use TrackAnyDevice\Core\Models\Device;
use TrackAnyDevice\Drivers\Contracts\DeviceDriverInterface;
use TrackAnyDevice\Drivers\ValueObjects\AddOnCommand;
use TrackAnyDevice\Drivers\ValueObjects\SignalObject;

/**
 * Generic GT06/Concox stream driver.
 *
 * Parses telemetry published by the Go server (server-gt06) to the
 * gt06:telemetry Redis Stream. Used as the default driver for any
 * device type with stream_channel = 'gt06'.
 */
class Gt06Driver implements DeviceDriverInterface
{
    public function getStreamChannel(): string
    {
        return 'gt06';
    }

    public function supportsStream(Device $device): bool
    {
        return $device->last_signal_at !== null
            && $device->last_signal_at->isAfter(now()->subMinutes(10));
    }

    public function parseEventToSignal(array $rawEvent, Device $device): SignalObject
    {
        return $this->parseStreamEvent($rawEvent);
    }

    public function parseSmsToSignal(string $rawSms, Device $device): SignalObject
    {
        return new SignalObject(
            eventType: SignalEventType::Update,
            source: SignalSource::GsmSms,
            rawPayload: $rawSms,
        );
    }

    public function requestSignal(string $signalType, Device $device): void {}

    public function setMode(string $mode, Device $device, array $params = []): void {}

    public function getMode(Device $device): ?string
    {
        return $device->metadata['working_mode'] ?? null;
    }

    public function onboardingAction(Device $device): void {}

    public function addOnCommands(): array
    {
        return [];
    }

    public function addOnCommand(string $commandName, array $parameters, Device $device): void {}

    private function parseStreamEvent(array $event): SignalObject
    {
        $alarmFlags = (int) ($event['alarm_flags'] ?? 0);

        $extra = [];
        if (isset($event['acc_on'])) {
            $extra['acc_on'] = filter_var($event['acc_on'], FILTER_VALIDATE_BOOLEAN);
        }

        return new SignalObject(
            eventType:  $this->resolveEventType($alarmFlags, $event['event'] ?? ''),
            source:     SignalSource::StreamGt06,
            latitude:   isset($event['latitude'])  ? (float) $event['latitude']  : null,
            longitude:  isset($event['longitude']) ? (float) $event['longitude'] : null,
            speed:      isset($event['speed'])     ? (float) $event['speed']     : null,
            direction:  isset($event['direction']) ? (int)   $event['direction'] : null,
            gpsFixed:   ! empty($event['gps_fixed']),
            alarmFlags: $alarmFlags,
            extra:      $extra,
            deviceTime: isset($event['timestamp'])
                ? CarbonImmutable::parse((string) $event['timestamp'])->utc()
                : null,
        );
    }

    private function resolveEventType(int $alarmFlags, string $event): SignalEventType
    {
        if ($event === 'device.login') {
            return SignalEventType::Registration;
        }
        if ($alarmFlags & 0x01) {
            return SignalEventType::Sos;
        }
        if ($alarmFlags & 0x02) {
            return SignalEventType::Alarm;
        }

        return SignalEventType::Update;
    }
}
