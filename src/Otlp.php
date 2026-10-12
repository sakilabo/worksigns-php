<?php

declare(strict_types=1);

final class Otlp
{
    private const METRICS = [
        'worksigns.input.keyboard.samples' => 'key_samples',
        'worksigns.input.other.samples' => 'other_samples',
        'worksigns.cpu.utilization.max' => 'cpu_max',
        'worksigns.memory.utilization.max' => 'memory_max',
        'worksigns.storage.utilization.max' => 'storage_max',
        'worksigns.codex.active' => 'codex_active',
        'worksigns.claude.active' => 'claude_active',
    ];

    public static function decode(string $body, string $contentType): array
    {
        $type = strtolower(trim(explode(';', $contentType, 2)[0]));
        if ($type === 'application/json') {
            try {
                $document = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new InvalidArgumentException('Invalid OTLP JSON', 0, $error);
            }
            return self::fromDocument($document);
        }
        if ($type === 'application/x-protobuf') {
            return self::fromProtobuf($body);
        }
        throw new InvalidArgumentException('Unsupported Content-Type');
    }

    private static function fromDocument(array $document): array
    {
        $result = [];
        foreach ($document['resourceMetrics'] ?? [] as $resourceMetrics) {
            [$source, $host] = self::resource(self::attributesFromJson($resourceMetrics['resource']['attributes'] ?? []));
            foreach ($resourceMetrics['scopeMetrics'] ?? [] as $scopeMetrics) {
                foreach ($scopeMetrics['metrics'] ?? [] as $metric) {
                    $field = self::METRICS[$metric['name'] ?? ''] ?? null;
                    if ($field === null) continue;
                    foreach ($metric['gauge']['dataPoints'] ?? [] as $point) {
                        if (!isset($point['timeUnixNano'], $point['asDouble'])) continue;
                        self::addPoint($result, $source, $host, (string)$point['timeUnixNano'], $field, $point['asDouble']);
                    }
                }
            }
        }
        return self::finish($result);
    }

    private static function fromProtobuf(string $body): array
    {
        $result = [];
        foreach (self::fields($body) as [$number, $wire, $resourceMetrics]) {
            if ($number !== 1 || $wire !== 2) continue;
            $attributes = [];
            $scopes = [];
            foreach (self::fields($resourceMetrics) as [$rmNumber, $rmWire, $value]) {
                if ($rmNumber === 1 && $rmWire === 2) $attributes = self::attributesFromProtobuf($value);
                if ($rmNumber === 2 && $rmWire === 2) $scopes[] = $value;
            }
            [$source, $host] = self::resource($attributes);
            foreach ($scopes as $scopeMetrics) {
                foreach (self::fields($scopeMetrics) as [$scopeNumber, $scopeWire, $metric]) {
                    if ($scopeNumber !== 2 || $scopeWire !== 2) continue;
                    $name = '';
                    $gauge = null;
                    foreach (self::fields($metric) as [$metricNumber, $metricWire, $value]) {
                        if ($metricNumber === 1 && $metricWire === 2) $name = $value;
                        if ($metricNumber === 5 && $metricWire === 2) $gauge = $value;
                    }
                    $field = self::METRICS[$name] ?? null;
                    if ($field === null || $gauge === null) continue;
                    foreach (self::fields($gauge) as [$gaugeNumber, $gaugeWire, $point]) {
                        if ($gaugeNumber !== 1 || $gaugeWire !== 2) continue;
                        $time = null;
                        $number = null;
                        foreach (self::fields($point) as [$pointNumber, $pointWire, $value]) {
                            if ($pointNumber === 3 && $pointWire === 1) $time = $value;
                            if ($pointNumber === 4 && $pointWire === 1) $number = unpack('evalue', $value)['value'];
                        }
                        if ($time !== null && $number !== null) {
                            $nano = unpack('Pvalue', $time)['value'];
                            self::addPoint($result, $source, $host, (string)$nano, $field, $number);
                        }
                    }
                }
            }
        }
        return self::finish($result);
    }

    // service.instance.id is the data source UUID. host.name is reference information and may be absent.
    private static function resource(array $attributes): array
    {
        $source = strtolower($attributes['service.instance.id'] ?? '');
        if ($source === '') throw new InvalidArgumentException('OTLP resource has no data source ID');
        return [$source, $attributes['host.name'] ?? null];
    }

    private static function attributesFromJson(array $attributes): array
    {
        $values = [];
        foreach ($attributes as $attribute) {
            $values[$attribute['key'] ?? ''] = (string)($attribute['value']['stringValue'] ?? '');
        }
        return $values;
    }

    private static function attributesFromProtobuf(string $resource): array
    {
        $values = [];
        foreach (self::fields($resource) as [$number, $wire, $keyValue]) {
            if ($number !== 1 || $wire !== 2) continue;
            $key = '';
            $value = '';
            foreach (self::fields($keyValue) as [$kvNumber, $kvWire, $part]) {
                if ($kvNumber === 1 && $kvWire === 2) $key = $part;
                if ($kvNumber === 2 && $kvWire === 2) {
                    foreach (self::fields($part) as [$avNumber, $avWire, $text]) {
                        if ($avNumber === 1 && $avWire === 2) $value = $text;
                    }
                }
            }
            $values[$key] = $value;
        }
        return $values;
    }

    private static function addPoint(array &$result, string $source, ?string $host, string $nano, string $field, mixed $value): void
    {
        if (!ctype_digit($nano)) throw new InvalidArgumentException('Invalid OTLP timestamp');
        $seconds = intdiv((int)$nano, 1_000_000_000);
        $time = (new DateTimeImmutable('@' . $seconds))->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $key = $source . "\0" . $nano;
        if (!isset($result[$key])) {
            $result[$key] = [
                'source_id' => $source,
                'datetime' => (int)$time->format('YmdHis'),
                'host_name' => $host,
                'key_samples' => null,
                'other_samples' => null,
                'cpu_max' => null,
                'memory_max' => null,
                'storage_max' => null,
                'codex_active' => null,
                'claude_active' => null,
            ];
        }
        $result[$key][$field] = str_ends_with($field, '_max') ? (float)$value : (int)$value;
    }

    private static function finish(array $result): array
    {
        foreach ($result as &$row) {
            // The minute had input, or a message to Codex or Claude Code. Readers of the column need not know the metrics.
            // A metric the data source does not record is absent and stays null.
            $row['active'] = $row['key_samples'] > 0 || $row['other_samples'] > 0 || $row['codex_active'] === 1 || $row['claude_active'] === 1 ? 1 : 0;
        }
        unset($row);
        return array_values($result);
    }

    private static function fields(string $message): array
    {
        $fields = [];
        $offset = 0;
        $length = strlen($message);
        while ($offset < $length) {
            $tag = self::varint($message, $offset);
            $number = $tag >> 3;
            $wire = $tag & 7;
            if ($number === 0) throw new InvalidArgumentException('Invalid protobuf field');
            if ($wire === 0) $value = self::varint($message, $offset);
            elseif ($wire === 1) {
                $value = substr($message, $offset, 8);
                $offset += 8;
            } elseif ($wire === 2) {
                $size = self::varint($message, $offset);
                $value = substr($message, $offset, $size);
                $offset += $size;
            } elseif ($wire === 5) {
                $value = substr($message, $offset, 4);
                $offset += 4;
            } else throw new InvalidArgumentException('Unsupported protobuf wire type');
            if ($offset > $length) throw new InvalidArgumentException('Truncated protobuf message');
            $fields[] = [$number, $wire, $value];
        }
        return $fields;
    }

    private static function varint(string $message, int &$offset): int
    {
        $value = 0;
        $shift = 0;
        $length = strlen($message);
        do {
            if ($offset >= $length || $shift > 63) throw new InvalidArgumentException('Invalid protobuf varint');
            $byte = ord($message[$offset++]);
            $value |= ($byte & 0x7f) << $shift;
            $shift += 7;
        } while (($byte & 0x80) !== 0);
        return $value;
    }
}
