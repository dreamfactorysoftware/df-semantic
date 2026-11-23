<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Semantic catalog entries (glossary terms, metrics, verified queries) per
 * database service. `definition` is the kind-specific JSON shape.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semantic_entry')) {
            return;
        }
        Schema::create('semantic_entry', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('service_id')->unsigned();
            $t->foreign('service_id')->references('id')->on('service')->onDelete('cascade');
            $t->string('kind', 16);
            $t->string('name', 128);
            $t->text('description')->nullable();
            $t->mediumText('definition');
            $t->string('status', 16)->default('draft');
            $t->string('source', 16)->default('manual');
            $t->text('stale_reason')->nullable();
            $t->timestamp('approved_date')->nullable();
            $t->integer('approved_by_id')->unsigned()->nullable();
            $t->timestamp('created_date')->nullable();
            $t->timestamp('last_modified_date')->useCurrent();
            $t->integer('created_by_id')->unsigned()->nullable();
            $t->integer('last_modified_by_id')->unsigned()->nullable();
            $t->unique(['service_id', 'kind', 'name'], 'semantic_entry_service_kind_name_unique');
            $t->index(['service_id', 'status'], 'semantic_entry_service_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semantic_entry');
    }
};
