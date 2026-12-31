<?php

namespace Database\Seeders;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Location;
use App\Models\Territory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Explicit one-time setup, never run automatically by migrations or DatabaseSeeder. */
class TerritorySeeder extends Seeder
{
    public const array ZIP_CODES = [
        'Albuquerque' => ['87001', '87004', '87008', '87015', '87022', '87031', '87032', '87042', '87043', '87047', '87048', '87059', '87060', '87061', '87068', '87101', '87102', '87104', '87105', '87106', '87107', '87108', '87109', '87110', '87111', '87112', '87113', '87114', '87116', '87117', '87120', '87121', '87122', '87123', '87124', '87144', '87151'],
        'Santa Fe' => ['87501', '87505', '87506', '87508', '87535', '87552', '87573'],
        'Durango' => ['81121', '81122', '81137', '81301', '81303', '81321', '81323', '81326', '81327', '81328', '81330', '81334', '81335'],
        'Farmington' => ['87401', '87402', '87410', '87413', '87415', '87416', '87417', '87418', '87419', '87420', '87421'],
    ];

    public function run(RecordAuditEvent $audit): void
    {
        DB::transaction(function () use ($audit): void {
            $location = Location::query()->whereIn('name', ['New Mexico', 'Four Corners, NM'])->lockForUpdate()->sole();
            if (! $location->is_active) {
                throw new RuntimeException('Review the inactive New Mexico location before importing.');
            }

            if ($location->territories()->exists()) {
                $this->command?->warn('Territories already configured. No changes made.');

                return;
            }

            if ($location->servicePostalCodes()->exists()) {
                throw new RuntimeException('Review existing location ZIPs before importing.');
            }

            if ($location->name !== 'New Mexico') {
                $before = ['name' => $location->name];
                $location->name = 'New Mexico';
                $location->save();
                $audit->handle(AuditAction::LocationRenamed, $location, before: $before, after: ['name' => $location->name], location: $location);
            }
            foreach (self::ZIP_CODES as $name => $codes) {
                $territory = new Territory;
                $territory->name = $name;
                $territory->location_id = $location->id;
                $territory->is_active = true;
                $territory->large_only = false;
                $territory->save();
                foreach ($codes as $code) {
                    $row = $location->servicePostalCodes()->make();
                    $row->territory_id = $territory->id;
                    $row->postal_code = $code;
                    $row->save();
                }
                $audit->handle(AuditAction::TerritoryChanged, $location, after: ['territory_id' => $territory->id, 'name' => $name, 'is_active' => true, 'large_only' => false, 'zips' => $codes], location: $location);
            }
        });
    }
}
