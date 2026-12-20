<?php

use App\Models\GlossaryTerm;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    // Terms became editable: edits are version-checked, so existing terms start at version 1.
    public function up(): void
    {
        GlossaryTerm::whereNull('version')->update(['version' => 1]);
    }

    public function down(): void {}
};
