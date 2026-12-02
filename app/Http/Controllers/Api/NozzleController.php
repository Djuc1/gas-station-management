<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\FuelProduct;
use App\Models\Nozzle;
use App\Models\Pump;
use App\Models\Station;
use App\Models\StorageTank;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NozzleController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'nozzles.manage');

        $request->merge([
            'code' => strtoupper(trim((string) $request->input('code'))),
        ]);

        $validated = $request->validate([
            'pump_id' => ['required', 'integer', 'exists:pumps,id'],
            'fuel_product_id' => ['required', 'integer', 'exists:fuel_products,id'],
            'storage_tank_id' => ['required', 'integer', 'exists:storage_tanks,id'],
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:30'],
            'company_id' => ['prohibited'],
            'station_id' => ['prohibited'],
        ]);

        $user = $request->user();

        $nozzle = DB::transaction(function () use ($validated, $user) {
            $pumpQuery = Pump::query()
                ->whereKey($validated['pump_id']);

            if (! $user->hasRole('Super Admin')) {
                $pumpQuery
                    ->where('company_id', $user->company_id)
                    ->whereIn(
                        'station_id',
                        $user->stations()->select('stations.id')
                    );
            }

            // Lock the pump before checking its status or creating a nozzle.
            $pump = $pumpQuery->lockForUpdate()->firstOrFail();

            if ($pump->status !== 'active') {
                throw ValidationException::withMessages([
                    'pump_id' => 'Nozzles can only be created on active pumps.',
                ]);
            }

            $company = Company::query()->findOrFail($pump->company_id);
            $station = Station::query()->findOrFail($pump->station_id);

            $product = FuelProduct::query()
                ->findOrFail($validated['fuel_product_id']);

            $tank = StorageTank::query()
                ->findOrFail($validated['storage_tank_id']);

            if ($company->status !== 'active') {
                throw ValidationException::withMessages([
                    'pump_id' => 'The pump company is inactive.',
                ]);
            }

            if (
                $station->company_id !== $pump->company_id ||
                $station->status !== 'active'
            ) {
                throw ValidationException::withMessages([
                    'pump_id' => 'The pump station is invalid or inactive.',
                ]);
            }

            if (
                $product->company_id !== $pump->company_id ||
                $product->status !== 'active'
            ) {
                throw ValidationException::withMessages([
                    'fuel_product_id' => 'Select an active fuel product belonging to the pump company.',
                ]);
            }

            if (
                $tank->company_id !== $pump->company_id ||
                $tank->station_id !== $pump->station_id ||
                $tank->fuel_product_id !== $product->id ||
                $tank->status !== 'active'
            ) {
                throw ValidationException::withMessages([
                    'storage_tank_id' => 'Select an active tank belonging to the pump station and selected fuel product.',
                ]);
            }

            $duplicateCode = Nozzle::query()
                ->where('pump_id', $pump->id)
                ->where('code', $validated['code'])
                ->exists();

            if ($duplicateCode) {
                throw ValidationException::withMessages([
                    'code' => 'This nozzle code already exists for the selected pump.',
                ]);
            }

            return Nozzle::query()->create([
                'company_id' => $pump->company_id,
                'station_id' => $pump->station_id,
                'pump_id' => $pump->id,
                'fuel_product_id' => $product->id,
                'storage_tank_id' => $tank->id,
                'name' => $validated['name'],
                'code' => $validated['code'],
                'status' => 'active',
            ]);
        }, 3);

        return response()->json([
            'message' => 'Nozzle created successfully.',
            'nozzle' => $nozzle->load([
                'company:id,name',
                'station:id,name,code',
                'pump:id,name,code,status',
                'fuelProduct:id,name,code,unit',
                'storageTank:id,name,code',
            ]),
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'nozzles.view');

        $nozzles = $this->accessibleNozzles($request)
            ->with([
                'company:id,name',
                'station:id,name,code',
                'pump:id,name,code,status',
                'fuelProduct:id,name,code,unit',
                'storageTank:id,name,code',
            ])
            ->orderBy('name')
            ->paginate(15);

        return response()->json($nozzles);
    }

    public function show(Request $request, int $nozzle): JsonResponse
    {
        $this->requirePermission($request, 'nozzles.view');

        $nozzle = $this->accessibleNozzles($request)
            ->with([
                'company:id,name',
                'station:id,name,code',
                'pump:id,name,code,status',
                'fuelProduct:id,name,code,unit',
                'storageTank:id,name,code',
            ])
            ->whereKey($nozzle)
            ->firstOrFail();

        return response()->json([
            'nozzle' => $nozzle,
        ]);
    }

    private function accessibleNozzles(Request $request): Builder
    {
        $user = $request->user();

        if ($user->hasRole('Super Admin')) {
            return Nozzle::query();
        }

        return Nozzle::query()
            ->where('company_id', $user->company_id)
            ->whereIn(
                'station_id',
                $user->stations()->select('stations.id')
            );
    }

    private function requirePermission(
        Request $request,
        string $permission
    ): void {
        abort_unless(
            $request->user()?->can($permission),
            403,
            'You do not have permission to perform this action.'
        );
    }
}
