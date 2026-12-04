<?php

namespace App\Services;

use App\Models\Unit;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class UnitDirectory
{
    public function groups(): Collection
    {
        $aliases = ['instalasi kandungan dan kebidanan' => 'instalasi kebidanan dan kandungan'];

        return Unit::orderByDesc('is_active')->orderBy('id')->get(['id', 'nama'])
            ->groupBy(function (Unit $unit) use ($aliases) {
                $name = Str::lower(Str::squish($unit->nama));

                return $aliases[$name] ?? $name;
            })
            ->map(function ($units, $key) {
                $primary = $units->first();
                $name = $key === 'instalasi kebidanan dan kandungan'
                    ? 'Instalasi Kebidanan dan Kandungan'
                    : Str::squish($primary->nama);

                return ['id' => $primary->id, 'name' => $name, 'ids' => $units->pluck('id')];
            })
            ->sortKeys()
            ->values();
    }
}
