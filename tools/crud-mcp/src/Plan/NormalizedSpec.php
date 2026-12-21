<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Plan;

/**
 * 归一化后的 CRUD 业务规格。
 */
final readonly class NormalizedSpec
{
    /**
     * @param list<NormalizedField> $fields
     * @param list<string>          $actions
     * @param list<string>          $dependsOn
     */
    public function __construct(
        public NameMap $names,
        public array $fields,
        public array $actions,
        public array $dependsOn,
        public bool $growth,
        public string $idStrategy,
        public string $mode,
        public bool $runContractBuild,
        public string $title,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'names' => $this->names->toArray(),
            'fields' => array_map(static fn (NormalizedField $field): array => $field->toArray(), $this->fields),
            'actions' => $this->actions,
            'depends_on' => $this->dependsOn,
            'growth' => $this->growth,
            'id_strategy' => $this->idStrategy,
            'mode' => $this->mode,
            'run_contract_build' => $this->runContractBuild,
            'title' => $this->title,
        ];
    }
}
