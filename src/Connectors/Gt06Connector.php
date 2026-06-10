<?php

declare(strict_types=1);

namespace TrackAnyDevice\Gt06\Connectors;

use TrackAnyDevice\Drivers\Contracts\DeviceConnectorInterface;
use TrackAnyDevice\Core\Enums\DeviceCommandStatus;
use TrackAnyDevice\Core\Models\Device;
use TrackAnyDevice\Core\Models\DeviceCommand;
use Illuminate\Support\Facades\Redis;

/**
 * GT06 connector — routes outgoing commands to the Go GT06 server via Redis pub/sub.
 *
 * Command flow:
 *   Laravel / Filament → DeviceCommand queued → Gt06Connector::send()
 *   → PUBLISH gt06:cmd:{imei} {command_json}
 *   → Go server subscribes → encodes binary GT06 frame → writes to TCP socket
 */
class Gt06Connector implements DeviceConnectorInterface
{
    public function send(Device $device, DeviceCommand $command, string $message): void
    {
        $imei = $device->imei;

        if (! $imei) {
            $command->update([
                'status'        => DeviceCommandStatus::Failed,
                'failed_reason' => 'Device has no IMEI configured.',
            ]);

            return;
        }

        $channel = 'gt06:cmd:' . $imei;

        $payload = json_encode([
            'command_id' => $command->id,
            'imei'       => $imei,
            'payload'    => json_decode($message, true),
            'issued_at'  => now()->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $subscriberCount = Redis::connection('gt06')->publish($channel, $payload);

        if ($subscriberCount === 0) {
            $command->update([
                'status'          => DeviceCommandStatus::Queued,
                'command_payload' => $message,
                'failed_reason'   => 'No active GT06 server replica received the command (device may be offline).',
            ]);
        } else {
            $command->update([
                'status'          => DeviceCommandStatus::Sent,
                'command_payload' => $message,
                'sent_at'         => now(),
            ]);
        }
    }
}
