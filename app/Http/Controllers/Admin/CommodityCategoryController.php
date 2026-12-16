<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commodity;
use App\Models\CommodityCategory;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CommodityCategoryController extends Controller
{
    public function index()
    {
        $categories = CommodityCategory::latest()->paginate(10);

        return view('admin.categories.index', compact('categories'));
    }

    public function store(Request $request)
    {
        $validated = $this->validateCategoryRequest($request);

        CommodityCategory::create([
            'name' => trim($validated['name']),
            'slug' => Str::slug($validated['name']),
            'description' => $validated['description'] ?? null,
        ]);

        return redirect('/admin?tab=master')
            ->with('success', 'Kategori komoditas baru berhasil ditambahkan!');
    }

    public function update(Request $request, $id)
    {
        $category = CommodityCategory::findOrFail($id);
        $validated = $this->validateCategoryRequest($request, $id);

        $category->update([
            'name' => trim($validated['name']),
            'slug' => Str::slug($validated['name']),
            'description' => $validated['description'] ?? null,
        ]);

        return redirect('/admin?tab=master')
            ->with('success', 'Kategori komoditas berhasil diperbarui!');
    }

    /**
     * Validasi nama kategori unik secara case-insensitive.
     *
     * @return array<string, mixed>
     */
    private function validateCategoryRequest(Request $request, ?string $ignoreId = null): array
    {
        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                function (string $attribute, mixed $value, Closure $fail) use ($ignoreId): void {
                    $normalized = mb_strtolower(trim((string) $value));
                    $query = CommodityCategory::whereRaw('LOWER(name) = ?', [$normalized]);
                    if ($ignoreId !== null) {
                        $query->where('id', '!=', $ignoreId);
                    }

                    if ($query->exists()) {
                        $fail('Nama kategori sudah terdaftar.');
                    }
                },
            ],
            'description' => 'nullable|string',
        ], [
            'name.required' => 'Nama kategori wajib diisi.',
        ]);
    }

    public function destroy($id)
    {
        $category = CommodityCategory::findOrFail($id);

        if (Commodity::where('category', $category->name)->exists()) {
            return redirect('/admin?tab=master')
                ->with('error', 'Kategori "'.$category->name.'" tidak dapat dihapus karena masih digunakan oleh komoditas master.');
        }

        $category->delete();

        return redirect('/admin?tab=master')
            ->with('success', 'Kategori komoditas berhasil dihapus.');
    }
}
