<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client feedback on the v4 holder report (additive; no amount changes):
 *  - creator_contract_versions.contract_code: a contract ID that starts from the titular, T0001-C001.
 *    Every version of the same contract (same titular and film, or the same paper reference) keeps
 *    the code; contract_reference stays the free text of the signed document.
 *  - holder_viewer_pseudonyms: one persistent pseudonym per (titular, viewer), numbered per titular,
 *    so S000001 means the same person in every report of that titular and nothing at another one.
 *    reporting_sale_allocations.viewer_code keeps it on the share itself, so it survives the
 *    deletion of the viewer's account.
 *  - reporting_country_rules: the VAT regime of a delivery country, with its own validity period,
 *    taking precedence over the general rule for foreign countries.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('creator_contract_versions', 'contract_code')) {
            Schema::table('creator_contract_versions', function (Blueprint $table): void {
                $table->string('contract_code', 32)->nullable()->after('contract_reference')->index();
            });
        }

        if (! Schema::hasTable('holder_viewer_pseudonyms')) {
            Schema::create('holder_viewer_pseudonyms', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('content_creator_id')->constrained('content_creators')->cascadeOnDelete();
                // Kept (null) when the account is deleted, so the number is never given to someone else.
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedInteger('sequence');
                $table->string('code', 16);
                $table->timestamps();
                $table->unique(['content_creator_id', 'user_id']);
                $table->unique(['content_creator_id', 'sequence']);
            });
        }

        if (! Schema::hasColumn('reporting_sale_allocations', 'viewer_code')) {
            Schema::table('reporting_sale_allocations', function (Blueprint $table): void {
                $table->string('viewer_code', 16)->nullable()->after('holder_name');
            });
        }

        if (! Schema::hasTable('reporting_country_rules')) {
            Schema::create('reporting_country_rules', function (Blueprint $table): void {
                $table->id();
                $table->string('country_code', 2);
                // domestic = taxed (at vat_rate, else the domestic rate), export = 0%, unvalidated = not classified.
                $table->string('regime', 16);
                $table->decimal('vat_rate', 5, 2)->nullable();
                $table->timestamp('effective_from');
                $table->timestamp('effective_until')->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('notes', 500)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['country_code', 'effective_from']);
            });
        }

        $this->backfillContractCodes();
        $this->backfillViewerPseudonyms();
    }

    public function down(): void
    {
        Schema::dropIfExists('reporting_country_rules');
        Schema::dropIfExists('holder_viewer_pseudonyms');
        Schema::table('reporting_sale_allocations', fn (Blueprint $table) => $table->dropColumn('viewer_code'));
        Schema::table('creator_contract_versions', fn (Blueprint $table) => $table->dropColumn('contract_code'));
    }

    /** Same titular + same paper reference, else same titular + same film = one contract; numbered in order of creation. */
    private function backfillContractCodes(): void
    {
        $versions = DB::table('creator_contract_versions')->whereNull('contract_code')->orderBy('id')->get();
        $holderCodes = DB::table('content_creators')->pluck('code', 'id');
        $next = [];
        $codes = [];
        foreach ($versions as $version) {
            $holderId = (int) $version->content_creator_id;
            $reference = trim((string) $version->contract_reference);
            $key = $holderId.'|'.($reference !== '' ? 'ref:'.mb_strtolower($reference) : 'film:'.$version->content_id);
            if (! isset($codes[$key])) {
                $next[$holderId] = ($next[$holderId] ?? 0) + 1;
                $holderCode = $holderCodes[$holderId] ?? sprintf('T%04d', $holderId);
                $codes[$key] = sprintf('%s-C%03d', $holderCode, $next[$holderId]);
            }
            DB::table('creator_contract_versions')->where('id', $version->id)->update(['contract_code' => $codes[$key]]);
        }
    }

    /** Numbers the viewers of each titular in the order of their first purchase. */
    private function backfillViewerPseudonyms(): void
    {
        $sequence = [];
        $known = [];
        DB::table('reporting_sale_allocations')
            ->join('reporting_sales', 'reporting_sales.id', '=', 'reporting_sale_allocations.reporting_sale_id')
            ->whereNotNull('reporting_sale_allocations.content_creator_id')
            ->orderBy('reporting_sales.purchased_at')->orderBy('reporting_sale_allocations.id')
            ->select('reporting_sale_allocations.id', 'reporting_sale_allocations.content_creator_id', 'reporting_sales.buyer_user_id')
            ->get()
            ->each(function ($row) use (&$sequence, &$known): void {
                $holderId = (int) $row->content_creator_id;
                $userId = $row->buyer_user_id !== null ? (int) $row->buyer_user_id : null;
                $key = $holderId.'|'.($userId ?? 'alloc:'.$row->id);
                if (! isset($known[$key])) {
                    $sequence[$holderId] = ($sequence[$holderId] ?? 0) + 1;
                    $code = sprintf('S%06d', $sequence[$holderId]);
                    DB::table('holder_viewer_pseudonyms')->insert([
                        'content_creator_id' => $holderId, 'user_id' => $userId, 'sequence' => $sequence[$holderId], 'code' => $code,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $known[$key] = $code;
                }
                DB::table('reporting_sale_allocations')->where('id', $row->id)->update(['viewer_code' => $known[$key]]);
            });
    }
};
