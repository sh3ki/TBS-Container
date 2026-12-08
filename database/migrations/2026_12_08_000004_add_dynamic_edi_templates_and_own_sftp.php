<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('edi_profile_directions', 'template_text')) {
            Schema::table('edi_profile_directions', function (Blueprint $table): void {
                $table->longText('template_text')->nullable()->after('sample_content');
            });
        }

        $profilesTable = DB::getTablePrefix().'edi_profiles';
        DB::statement("ALTER TABLE `{$profilesTable}` MODIFY destination_type ENUM('cache_csp','http','https','sftp','own_sftp','ftp','ftps','file','email','manual') NOT NULL DEFAULT 'manual'");

        $inTemplate = implode("\n", [
            'UNB+UNOA:2+FJPPHMNL+MSC+{{value:now_yymmdd_hi}}+{{counter:interchange}}',
            '[[EACH_TRANSACTION]]',
            'UNH+{{counter:message}}+CODECO:D:95B:UN:ITG13',
            'BGM+34+{{counter:message}}+9',
            'NAD+CF+MSC:160:166',
            'EQD+CN+{{field:container_no}}+{{field:iso_code}}:102:5++3+{{value:load_code}}',
            'DTM+7:{{field:date_added:YmdHi}}:203',
            'LOC+165+PHMNL:139:6+MNL10:BER:ZZZ',
            'TDT+20++1++{{field:plate_no}}+++{{field:hauler}}::ZZZ',
            'IMD+B+38+{{field:class}}:ZZZ:ZZZ',
            'FTX+QQD+{{field:class}}',
            'CNT+16:1',
            'UNT+10+{{counter:message}}',
            '[[END_TRANSACTION]]',
            'UNZ+{{counter:transaction_count}}+{{counter:interchange}}',
        ]);
        $outTemplate = implode("\n", [
            'UNB+UNOA:2+FJPPHMNL+MSC+{{value:now_yymmdd_hi}}+{{counter:interchange}}',
            '[[EACH_TRANSACTION]]',
            'UNH+{{counter:message}}+CODECO:D:95B:UN:ITG13',
            'BGM+36+{{counter:message}}+9',
            'NAD+CF+MSC:160:166',
            'EQD+CN+{{field:container_no}}+{{field:iso_code}}:102:5++2+{{value:load_code}}',
            'RFF+BN:{{field:booking}}',
            'TMD+3',
            'DTM+7:{{field:date_added:YmdHi}}:203',
            'LOC+165+PHMNL:139:6+MNL10:BER:ZZZ',
            'SEL+{{field:seal_no}}+SH',
            'TDT+20++1++{{field:plate_no}}:172+++{{field:hauler}}',
            'CNT+12:1',
            'UNT+13+{{counter:message}}',
            '[[END_TRANSACTION]]',
            'UNZ+{{counter:transaction_count}}+{{counter:interchange}}',
        ]);

        $profileIds = DB::table('edi_profiles')->where('legacy_key', 'MSC')->pluck('profile_id');
        foreach ($profileIds as $profileId) {
            DB::table('edi_profile_directions')->updateOrInsert(
                ['profile_id' => $profileId, 'direction' => 'IN'],
                [
                    'file_type' => 'EDI', 'template_text' => $inTemplate,
                    'updated_at' => now(), 'created_at' => now(),
                ]
            );
            DB::table('edi_profile_directions')->updateOrInsert(
                ['profile_id' => $profileId, 'direction' => 'OUT'],
                [
                    'file_type' => 'EDI', 'template_text' => $outTemplate,
                    'updated_at' => now(), 'created_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::table('edi_profile_directions', function (Blueprint $table): void {
            $table->dropColumn('template_text');
        });

        $profilesTable = DB::getTablePrefix().'edi_profiles';
        DB::statement("ALTER TABLE `{$profilesTable}` MODIFY destination_type ENUM('cache_csp','http','https','sftp','ftp','ftps','file','email','manual') NOT NULL DEFAULT 'manual'");
    }
};
