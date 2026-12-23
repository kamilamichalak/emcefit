<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Scheduling\Actions\CreateClassType;
use App\Domain\Scheduling\Actions\UpdateClassType;
use App\Domain\Scheduling\Models\ClassType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreClassTypeRequest;
use App\Http\Requests\Admin\UpdateClassTypeRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ClassTypeController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/ClassTypes/Index', [
            'classTypes' => ClassType::query()
                ->orderBy('name')
                ->get()
                ->map(fn (ClassType $classType): array => [
                    'id' => $classType->id,
                    'name' => $classType->name,
                    'description' => $classType->description,
                    'required_equipment' => $classType->required_equipment,
                    'color' => $classType->color,
                    'icon' => $classType->icon,
                    'default_capacity' => $classType->default_capacity,
                    'has_variants' => $classType->has_variants,
                ]),
            // biblioteka wariantów (np. TBC: małe piłki, hantle…) — zarządzanie rzadkie, na dole strony
            'variants' => \App\Domain\Scheduling\Models\ClassVariant::query()->orderBy('hidden')->orderBy('name')->get(['id', 'name', 'hidden']),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Admin/ClassTypes/Create');
    }

    public function store(StoreClassTypeRequest $request, CreateClassType $createClassType): RedirectResponse
    {
        $created = $createClassType->handle($request->toData());
        \App\Domain\Scheduling\Models\ClassType::query()->whereKey($created->id)->update(['has_variants' => $request->boolean('has_variants')]);

        return redirect()->route('admin.class-types.index')
            ->with('success', 'Typ zajęć został dodany.');
    }

    public function edit(ClassType $classType): Response
    {
        return Inertia::render('Admin/ClassTypes/Edit', [
            'classType' => [
                'id' => $classType->id,
                'name' => $classType->name,
                'description' => $classType->description,
                'required_equipment' => $classType->required_equipment,
                'color' => $classType->color,
                'icon' => $classType->icon,
                'default_capacity' => $classType->default_capacity,
                'has_variants' => $classType->has_variants,
            ],
        ]);
    }

    public function update(UpdateClassTypeRequest $request, ClassType $classType, UpdateClassType $updateClassType): RedirectResponse
    {
        $updateClassType->handle($classType, $request->toData());
        $classType->update(['has_variants' => $request->boolean('has_variants')]);

        return redirect()->route('admin.class-types.index')
            ->with('success', 'Typ zajęć został zaktualizowany.');
    }

    public function destroy(ClassType $classType): RedirectResponse
    {
        if ($classType->classGroups()->exists()) {
            return back()->with('error', 'Tego typu zajęć nie można usunąć — jest w grafiku (także w minionych miesiącach).');
        }

        $classType->delete();

        return redirect()->route('admin.class-types.index')
            ->with('success', 'Typ zajęć został usunięty.');
    }
}
