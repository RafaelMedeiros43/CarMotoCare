<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// users.role (docs/data/data-model.md, secção 3): papel da conta, USER (por defeito) ou ADMIN.
// As contas que já existem ficam USER. O primeiro administrador cria-se com "php artisan users:role <email> ADMIN".
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 10)->default('USER')->after('password_hash');
        });

        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_valid CHECK (role IN ('USER', 'ADMIN'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_valid');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
