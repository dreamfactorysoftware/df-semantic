<?php

namespace DreamFactory\Core\Semantic;

use DreamFactory\Core\Contracts\DataModelEnricherInterface;
use DreamFactory\Core\Events\ServiceDeletedEvent;
use DreamFactory\Core\Semantic\Enricher\SemanticModelEnricher;
use DreamFactory\Core\Semantic\Models\SemanticEntry;
use DreamFactory\Core\Semantic\Resources\SemanticResource;
use DreamFactory\Core\System\Components\SystemResourceManager;
use DreamFactory\Core\System\Components\SystemResourceType;

class ServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function register(): void
    {
        // Admin API under /api/v2/system/semantic/...
        $this->app->resolving('df.system.resource', function (SystemResourceManager $rm) {
            $rm->addType(new SystemResourceType([
                'name'        => 'semantic',
                'label'       => 'Semantic Catalog',
                'description' => 'Glossary terms, metrics and verified queries that give AI agents the business meaning of a database API.',
                'class_name'  => SemanticResource::class,
            ]));
        });

        // Approved entries join the data model MCP get_data_model serves. Needs
        // df-core with DataModelEnricherInterface; older cores simply skip it.
        if (interface_exists(DataModelEnricherInterface::class)) {
            $this->app->singleton(SemanticModelEnricher::class);
            $this->app->tag([SemanticModelEnricher::class], DataModelEnricherInterface::TAG);
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // The foreign key cascades too, but a SQLite system database may run without
        // foreign key enforcement.
        $this->app['events']->listen(ServiceDeletedEvent::class, static function ($event): void {
            SemanticEntry::where('service_id', (int) $event->service->getKey())->delete();
        });
    }
}
