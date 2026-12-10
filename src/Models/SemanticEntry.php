<?php

namespace DreamFactory\Core\Semantic\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One catalog entry for a database service: a glossary term, a metric, a
 * verified query or a note. `definition` holds the kind-specific shape (see Definition).
 *
 * @property int         $id
 * @property int         $service_id
 * @property string      $kind
 * @property string      $name
 * @property string|null $description
 * @property array       $definition
 * @property string      $status      draft|approved|stale
 * @property string      $source      manual|drafted|harvested|imported|seeded
 * @property string|null $stale_reason
 */
class SemanticEntry extends Model
{
    public const STATUSES = ['draft', 'approved', 'stale'];
    public const SOURCES = ['manual', 'drafted', 'harvested', 'imported', 'seeded'];

    protected $table = 'semantic_entry';

    const CREATED_AT = 'created_date';
    const UPDATED_AT = 'last_modified_date';

    protected $fillable = [
        'service_id', 'kind', 'name', 'description', 'definition', 'status', 'source', 'stale_reason',
        'approved_date', 'approved_by_id', 'created_by_id', 'last_modified_by_id',
    ];

    protected $casts = [
        'service_id' => 'integer',
        'definition' => 'array',
        'approved_by_id' => 'integer',
        'created_by_id' => 'integer',
        'last_modified_by_id' => 'integer',
        'approved_date' => 'datetime',
    ];

    /** @return array<string, mixed> */
    public function toApi(string $serviceName): array
    {
        return [
            'id' => $this->id,
            'service' => $serviceName,
            'kind' => $this->kind,
            'name' => $this->name,
            'description' => $this->description,
            'definition' => $this->definition,
            'status' => $this->status,
            'source' => $this->source,
            'stale_reason' => $this->stale_reason,
            'approved_date' => $this->approved_date?->toIso8601String(),
            'approved_by_id' => $this->approved_by_id,
            'created_date' => $this->created_date?->toIso8601String(),
            'last_modified_date' => $this->last_modified_date?->toIso8601String(),
        ];
    }
}
