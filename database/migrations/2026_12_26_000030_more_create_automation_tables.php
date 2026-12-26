<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The name ends like the first migration on purpose: whoever removes the extension after going back to 1.0.3 takes this one out as well.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('automation_rules', 'plus')) {
            return;
        }
        Schema::table('automation_rules', function (Blueprint $table): void {
            // A rule that uses something 1.0.3 does not know lives here; the older columns hold a rule that does nothing.
            $table->mediumText('plus')->nullable();
            $table->string('plus_kind', 10)->nullable();
            $table->boolean('plus_on')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('automation_rules', fn (Blueprint $table) => $table->dropColumn(['plus', 'plus_kind', 'plus_on']));
    }
};
