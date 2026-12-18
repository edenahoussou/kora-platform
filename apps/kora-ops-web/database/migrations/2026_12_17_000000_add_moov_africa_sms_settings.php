<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $rows = [
            ['name' => 'moovEnabled', 'payload' => json_encode(false, JSON_THROW_ON_ERROR)],
            ['name' => 'moovUsername', 'payload' => json_encode(null, JSON_THROW_ON_ERROR)],
            ['name' => 'moovPassword', 'payload' => json_encode(null, JSON_THROW_ON_ERROR)],
            ['name' => 'moovApiKey', 'payload' => json_encode(null, JSON_THROW_ON_ERROR)],
            ['name' => 'moovSenderId', 'payload' => json_encode('KORAEXPRESS', JSON_THROW_ON_ERROR)],
            ['name' => 'moovBaseUrl', 'payload' => json_encode('https://smsapi.moov.bj:8443', JSON_THROW_ON_ERROR)],
        ];

        foreach ($rows as $row) {
            DB::table('settings')->insertOrIgnore([
                'group' => 'integrations',
                'name' => $row['name'],
                'locked' => false,
                'payload' => $row['payload'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')
            ->where('group', 'integrations')
            ->whereIn('name', ['moovEnabled', 'moovUsername', 'moovPassword', 'moovApiKey', 'moovSenderId', 'moovBaseUrl'])
            ->delete();
    }
};
