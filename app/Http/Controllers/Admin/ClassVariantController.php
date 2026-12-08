<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Scheduling\Models\ClassSchedule;
use App\Domain\Scheduling\Models\ClassVariant;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Warianty zajęć (np. TBC: „Duże piłki”) — biblioteka Majki i przypisanie do konkretnych zajęć.
 */
class ClassVariantController extends Controller
{
    /** Nowy wariant w bibliotece (z listy „+ Dodaj nowy…”). */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $name = trim($data['name']);

        // ten sam wariant już jest (np. ukryty) — przywracamy go zamiast dublować
        ClassVariant::query()->firstOrCreate(['name' => $name])->update(['hidden' => false]);

        return back()->with('success', "Dodano wariant „{$name}”.");
    }

    /** Zmiana nazwy albo ukrycie/przywrócenie wariantu. */
    public function update(Request $request, ClassVariant $variant): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60', Rule::unique('class_variants', 'name')->ignore($variant->id)],
            'hidden' => ['sometimes', 'boolean'],
        ]);

        $variant->update($data);

        return back()->with('success', 'Zapisano.');
    }

    /** Wariant dla jednych zajęć (szczegóły dnia w Harmonogramie). */
    public function assign(Request $request, ClassSchedule $occurrence): RedirectResponse
    {
        $data = $request->validate(['class_variant_id' => ['nullable', 'integer', 'exists:class_variants,id']]);

        $occurrence->update(['class_variant_id' => $data['class_variant_id'] ?? null]);

        return back();
    }

    /** Warianty dla wielu zajęć naraz (lista miesiąca „Uzupełnij”). */
    public function assignMany(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'max:200'],
            'items.*.id' => ['required', 'integer', 'exists:class_schedule,id'],
            'items.*.class_variant_id' => ['nullable', 'integer', 'exists:class_variants,id'],
        ]);

        foreach ($data['items'] as $item) {
            ClassSchedule::query()->whereKey($item['id'])->update(['class_variant_id' => $item['class_variant_id'] ?? null]);
        }

        return back()->with('success', 'Warianty zapisane.');
    }
}
