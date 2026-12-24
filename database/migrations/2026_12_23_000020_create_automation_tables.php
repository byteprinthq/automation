<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            // The rule acts with the rights of this person: whoever saved it last.
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->string('name', 80);
            $table->boolean('on');
            // What it waits for, once more as a word of its own to search by.
            $table->string('kind', 10);
            $table->json('starts');
            $table->json('only');
            // Encrypted: the address of a web hook is as good as a password.
            $table->mediumText('steps');
            $table->json('memory');
            // Why it was switched off by itself.
            $table->string('note', 20)->nullable();
            // Times are UTC and no "timestamp", which some databases change by themselves.
            $table->dateTime('next_at')->nullable();
            $table->timestamps();
            $table->index(['on', 'kind', 'next_at']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        Schema::create('automation_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->unsignedBigInteger('rule_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            // The moment it is for. A second worker with the same moment finds it taken.
            $table->string('mark', 80);
            $table->string('status', 10);
            $table->json('why');
            $table->mediumText('steps');
            $table->unsignedSmallInteger('step');
            $table->unsignedInteger('turn');
            $table->json('log');
            $table->json('data');
            $table->string('note', 20)->nullable();
            $table->boolean('cancel');
            $table->boolean('power');
            $table->unsignedTinyInteger('depth');
            $table->dateTime('wake_at')->nullable();
            $table->dateTime('busy_at')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->unique(['rule_id', 'mark']);
            $table->index(['server_id', 'status']);
            $table->index(['status', 'wake_at']);
            $table->index(['rule_id', 'started_at']);
            $table->foreign('rule_id')->references('id')->on('automation_rules')->cascadeOnDelete();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        // What was seen of a server the last time. Only servers with a rule that needs it are looked at.
        Schema::create('automation_servers', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->primary();
            $table->string('state', 10)->nullable();
            $table->unsignedBigInteger('uptime');
            $table->dateTime('seen_at')->nullable();
            // It went off and it is not clear yet whether somebody wanted that.
            $table->dateTime('out_at')->nullable();
            $table->dateTime('out_from')->nullable();
            $table->boolean('out_said');
            $table->integer('players')->nullable();
            $table->text('lines')->nullable();
            $table->dateTime('lines_at')->nullable();
            $table->dateTime('gap_at')->nullable();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_servers');
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_rules');
    }
};
