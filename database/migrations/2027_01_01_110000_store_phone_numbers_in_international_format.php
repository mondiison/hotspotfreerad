<?php

use App\Support\PhoneNumbers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * International step 2b (2027-01-01): phone numbers are stored in E.164
 * ("+2348012345678"). Until now only 11-digit Nigerian numbers
 * ("08012345678") could be saved, so every existing value is read as a
 * Nigerian number. Values that can't be read are left untouched.
 */
return new class extends Migration
{
    private const TABLES = ['customers', 'pppoe_subscribers', 'pos_devices', 'customer_accounts'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)
                ->whereNotNull('phone')
                ->where('phone', '!=', '')
                ->where('phone', 'not like', '+%')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($table): void {
                    foreach ($rows as $row) {
                        $e164 = PhoneNumbers::normalize($row->phone, 'NG');

                        if ($e164 !== null && $e164 !== $row->phone) {
                            DB::table($table)->where('id', $row->id)->update(['phone' => $e164]);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)
                ->where('phone', 'like', '+234%')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($table): void {
                    foreach ($rows as $row) {
                        DB::table($table)->where('id', $row->id)->update(['phone' => '0'.substr($row->phone, 4)]);
                    }
                });
        }
    }
};
