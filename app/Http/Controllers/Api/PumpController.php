<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Pump;
use App\Models\Station;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PumpController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'pumps.view');

        $pumps = $this->accessiblePumps($request)
            ->with([
                'company:id,name',
                'station:id,name,code',
            ])
            ->withCount('nozzles')
            ->orderBy('name')
            ->paginate(15);

        return response()->json($pumps);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'pumps.manage');

        $user = $request->user();
        $isSuperAdmin = $user->hasRole('Super Admin');

        $rules = [
            'station_id' => [
                'required',
                'integer',
                'exists:stations,id',
            ],
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:30'],
            'status' => [
                'sometimes',
                'required',
                Rule::in(['active', 'inactive']),
            ],
        ];

        // Only Super Admin can choose the company.
        $rules['company_id'] = $isSuperAdmin
            ? ['required', 'integer', 'exists:companies,id']
            : ['prohibited'];

        $validated = $request->validate($rules);

        if ($isSuperAdmin) {
            $companyId = (int) $validated['company_id'];
        } else {
            abort_unless(
                $user->company_id !== null,
                403,
                'Your account is not assigned to a company.'
            );

            $companyId = (int) $user->company_id;
        }

        $company = Company::query()
            ->whereKey($companyId)
            ->where('status', 'active')
            ->first();

        abort_unless(
            $company,
            422,
            'The selected company does not exist or is inactive.'
        );

        // Non-admin users can only use stations assigned to them.
        $stationQuery = Station::query()
            ->whereKey($validated['station_id'])
            ->where('company_id', $companyId)
            ->where('status', 'active');

        if (! $isSuperAdmin) {
            $stationQuery->whereIn(
                'stations.id',
                $user->stations()->select('stations.id')
            );
        }

        $station = $stationQuery->first();

        abort_unless(
            $station,
            422,
            'The selected station is inactive, inaccessible, or does not belong to this company.'
        );

        $validated['code'] = strtoupper(trim($validated['code']));

        $request->validate([
            'code' => [
                'required',
                'string',
                'max:30',
                Rule::unique('pumps', 'code')
                    ->where('station_id', $station->id),
            ],
        ]);

        $pump = Pump::create([
            'company_id' => $companyId,
            'station_id' => $station->id,
            'name' => $validated['name'],
            'code' => $validated['code'],
            'status' => $validated['status'] ?? 'active',
        ]);

        return response()->json([
            'message' => 'Pump created successfully.',
            'pump' => $pump->load([
                'company:id,name',
                'station:id,name,code',
            ])->loadCount('nozzles'),
        ], 201);
    }

    public function show(Request $request, int $pump): JsonResponse
    {
        $this->requirePermission($request, 'pumps.view');

        $pump = $this->accessiblePumps($request)
            ->with([
                'company:id,name',
                'station:id,name,code',
                'nozzles:id,pump_id,name,code,fuel_product_id,storage_tank_id,status',
                'nozzles.fuelProduct:id,name,code,unit',
                'nozzles.storageTank:id,name,code',
            ])
            ->whereKey($pump)
            ->firstOrFail();

        return response()->json([
            'pump' => $pump,
        ]);
    }

    public function update(Request $request, int $pump): JsonResponse
    {
        $this->requirePermission($request, 'pumps.manage');

        $accessiblePump = $this->accessiblePumps($request)
            ->whereKey($pump)
            ->firstOrFail();

        if ($request->has('code') && is_string($request->input('code'))) {
            $request->merge([
                'code' => strtoupper(trim($request->input('code'))),
            ]);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:30',
                Rule::unique('pumps', 'code')
                    ->where('station_id', $accessiblePump->station_id)
                    ->ignore($accessiblePump->id),
            ],
            'status' => [
                'sometimes',
                'required',
                Rule::in(['active', 'inactive']),
            ],
            'company_id' => ['prohibited'],
            'station_id' => ['prohibited'],
        ]);

        DB::transaction(function () use ($accessiblePump, $validated) {
            $pump = Pump::query()
                ->whereKey($accessiblePump->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                ($validated['status'] ?? null) === 'inactive'
                && $pump->status !== 'inactive'
            ) {
                if ($pump->nozzles()->where('status', 'active')->exists()) {
                    throw ValidationException::withMessages([
                        'pump' => [
                            'Deactivate all active nozzles assigned to this pump before deactivating the pump.',
                        ],
                    ]);
                }
            }

            $pump->update($validated);
        }, 3);

        return response()->json([
            'message' => 'Pump updated successfully.',
            'pump' => Pump::query()
                ->with([
                    'company:id,name',
                    'station:id,name,code',
                ])
                ->withCount('nozzles')
                ->findOrFail($accessiblePump->id),
        ]);
    }

    public function deactivate(Request $request, int $pump): JsonResponse
    {
        $this->requirePermission($request, 'pumps.manage');

        $accessiblePump = $this->accessiblePumps($request)
            ->whereKey($pump)
            ->firstOrFail();

        DB::transaction(function () use ($accessiblePump) {
            $pump = Pump::query()
                ->whereKey($accessiblePump->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($pump->status === 'inactive') {
                return;
            }

            if ($pump->nozzles()->where('status', 'active')->exists()) {
                throw ValidationException::withMessages([
                    'pump' => [
                        'Deactivate all active nozzles assigned to this pump before deactivating the pump.',
                    ],
                ]);
            }

            $pump->update([
                'status' => 'inactive',
            ]);
        }, 3);

        return response()->json([
            'message' => 'Pump deactivated successfully.',
            'pump' => Pump::query()
                ->with([
                    'company:id,name',
                    'station:id,name,code',
                ])
                ->withCount('nozzles')
                ->findOrFail($accessiblePump->id),
        ]);
    }

    private function accessiblePumps(Request $request): Builder
    {
        $user = $request->user();

        if ($user->hasRole('Super Admin')) {
            return Pump::query();
        }

        return Pump::query()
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
