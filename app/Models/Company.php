<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'registration_number',
    'email',
    'phone',
    'address',
    'status',
])]
class Company extends Model
{
    public function stations(): HasMany
    {
        return $this->hasMany(Station::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function suppliers(): HasMany
    {
        return $this->hasMany(Supplier::class);
    }

    public function fuelDeliveries(): HasMany
    {
        return $this->hasMany(FuelDelivery::class);
    }

    public function pumps(): HasMany
    {
        return $this->hasMany(Pump::class);
    }

    public function nozzles(): HasMany
    {
        return $this->hasMany(Nozzle::class);
    }
}
