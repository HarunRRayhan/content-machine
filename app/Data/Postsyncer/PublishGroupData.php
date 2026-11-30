<?php

namespace App\Data\Postsyncer;

use InvalidArgumentException;

/**
 * The frozen payload handed to one per-group child job (D-16/D-20).
 *
 * A plain readonly DTO: it crosses the queue boundary as typed data and is
 * never handed to an Action as a raw array. It carries the group's own run and
 * lease tokens plus the planned-group snapshot, so a sibling child cannot
 * mutate another group's checkpoint row.
 */
final readonly class PublishGroupData
{
    /**
     * @param  array<int, array<string, mixed>>  $plannedGroups
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public string $subjectType,
        public int $subjectId,
        public int $slot,
        public int $sequence,
        public string $provider,
        public string $groupKey,
        public string $runToken,
        public ?string $leaseToken,
        public array $plannedGroups,
        public array $options,
        public ?string $operationId,
    ) {}

    /**
     * Rebuild the DTO from a serialized queue payload. Every required key is
     * validated before construction so a malformed payload fails before any
     * Action or row mutation is attempted (T-3-09).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $required = [
            'subjectType' => 'string',
            'subjectId' => 'int',
            'slot' => 'int',
            'sequence' => 'int',
            'provider' => 'string',
            'groupKey' => 'string',
            'runToken' => 'string',
            'plannedGroups' => 'array',
            'options' => 'array',
        ];

        foreach ($required as $key => $type) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("PublishGroupData is missing {$key}.");
            }

            $valid = match ($type) {
                'string' => is_string($data[$key]) && trim($data[$key]) !== '',
                'int' => is_int($data[$key]),
                'array' => is_array($data[$key]),
            };

            if (! $valid) {
                throw new InvalidArgumentException("PublishGroupData has an invalid {$key}.");
            }
        }

        $leaseToken = $data['leaseToken'] ?? null;
        $operationId = $data['operationId'] ?? null;

        if ($leaseToken !== null && ! is_string($leaseToken)) {
            throw new InvalidArgumentException('PublishGroupData has an invalid leaseToken.');
        }

        if ($operationId !== null && ! is_string($operationId)) {
            throw new InvalidArgumentException('PublishGroupData has an invalid operationId.');
        }

        return new self(
            subjectType: $data['subjectType'],
            subjectId: $data['subjectId'],
            slot: $data['slot'],
            sequence: $data['sequence'],
            provider: $data['provider'],
            groupKey: $data['groupKey'],
            runToken: $data['runToken'],
            leaseToken: $leaseToken,
            plannedGroups: $data['plannedGroups'],
            options: $data['options'],
            operationId: $operationId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'subjectType' => $this->subjectType,
            'subjectId' => $this->subjectId,
            'slot' => $this->slot,
            'sequence' => $this->sequence,
            'provider' => $this->provider,
            'groupKey' => $this->groupKey,
            'runToken' => $this->runToken,
            'leaseToken' => $this->leaseToken,
            'plannedGroups' => $this->plannedGroups,
            'options' => $this->options,
            'operationId' => $this->operationId,
        ];
    }
}
