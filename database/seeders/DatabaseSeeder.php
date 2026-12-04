<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Nothing, on purpose. It used to create an admin with known credentials; the panel now asks
     * for the first administrator itself while the instance has no user, in development as in
     * production, so there is one way in and no shared password to forget about.
     */
    public function run(): void {}
}
