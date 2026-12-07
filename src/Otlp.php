<?php

declare(strict_types=1);

final class Otlp
{
    private const AGENTS_METRIC = 'worksigns.agents.active';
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
                    $name = $metric['name'] ?? '';
                    $field = self::METRICS[$name] ?? null;
                    $isAgents = $name === self::AGENTS_METRIC;
                    if ($field === null && !$isAgents) continue;
                    foreach ($metric['gauge']['dataPoints'] ?? [] as $point) {
                        $value = $point['asDouble'] ?? ($isAgents ? ($point['asInt'] ?? null) : null);
                        // A point of an agent without a value is null, the same as 0.
                        if (!isset($point['timeUnixNano']) || ($value === null && !$isAgents)) continue;
                        $agent = $isAgents ? self::agentName(self::attributesFromJson($point['attributes'] ?? [])) : null;
                        self::addPoint($result, $source, $host, (string)$point['timeUnixNano'], $field, $value, $agent);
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
                    $isAgents = $name === self::AGENTS_METRIC;
                    if (($field === null && !$isAgents) || $gauge === null) continue;
                    foreach (self::fields($gauge) as [$gaugeNumber, $gaugeWire, $point]) {
                        if ($gaugeNumber !== 1 || $gaugeWire !== 2) continue;
                        $time = null;
                        $number = null;
                        $pointAttributes = [];
                        foreach (self::fields($point) as [$pointNumber, $pointWire, $value]) {
                            if ($pointNumber === 3 && $pointWire === 1) $time = $value;
                            if ($pointNumber === 4 && $pointWire === 1) $number = unpack('evalue', $value)['value'];
                            if ($isAgents && $pointNumber === 6 && $pointWire === 1) $number = unpack('Pvalue', $value)['value'];
                            if ($isAgents && $pointNumber === 7 && $pointWire === 2) {
                                [$key, $text] = self::attributeFromProtobuf($value);
                                $pointAttributes[$key] = $text;
                            }
                        }
                        if ($time !== null && ($number !== null || $isAgents)) {
                            $nano = unpack('Pvalue', $time)['value'];
                            $agent = $isAgents ? self::agentName($pointAttributes) : null;
                            self::addPoint($result, $source, $host, (string)$nano, $field, $number, $agent);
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
            [$key, $value] = self::attributeFromProtobuf($keyValue);
            $values[$key] = $value;
        }
        return $values;
    }

    private static function attributeFromProtobuf(string $keyValue): array
    {
        $key = '';
        $value = '';
        foreach (self::fields($keyValue) as [$number, $wire, $part]) {
            if ($number === 1 && $wire === 2) $key = $part;
            if ($number === 2 && $wire === 2) {
                foreach (self::fields($part) as [$valueNumber, $valueWire, $text]) {
                    if ($valueNumber === 1 && $valueWire === 2) $value = $text;
                }
            }
        }
        return [$key, $value];
    }

    private static function agentName(array $attributes): string
    {
        $name = $attributes['agent.name'] ?? '';
        if (trim($name) === '' || preg_match('//u', $name) !== 1) {
            throw new InvalidArgumentException('Invalid or missing agent.name');
        }
        return $name;
    }

    private static function addPoint(array &$result, string $source, ?string $host, string $nano, ?string $field, mixed $value, ?string $agent): void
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
                'agents' => [],
            ];
        }
        if ($agent !== null) {
            // The value of an agent is true, false, null (the same as 0) or a number of 0 or more.
            // It is active when it is true or 1 or more whatever the number is.
            if ($value !== null && !is_bool($value) && (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0)) {
                throw new InvalidArgumentException('Agent activity must be true, false, null or a number of 0 or more');
            }
            $result[$key]['agents'][$agent] = $value === null || is_bool($value) ? $value : ((float)$value == (int)$value ? (int)$value : (float)$value);
        } else {
            $result[$key][$field] = str_ends_with($field, '_max') ? (float)$value : (int)$value;
        }
    }

    private static function finish(array $result): array
    {
        foreach ($result as &$row) {
            // The legacy metrics of Codex and Claude Code are the agents codex and claude-code. The new metric takes precedence.
            foreach (['codex' => 'codex_active', 'claude-code' => 'claude_active'] as $name => $field) {
                if ($row[$field] === 0 || $row[$field] === 1) $row['agents'][$name] ??= $row[$field];
                unset($row[$field]);
            }
            $row['active'] = $row['key_samples'] > 0 || $row['other_samples'] > 0 || array_filter($row['agents'], 'agent_active') !== [] ? 1 : 0;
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
