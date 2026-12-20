<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Subcategory;
use App\Services\Catalog\CategoryImages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Optional custom photo of a category / subcategory tile. Leave empty = automatic product photo.
 * Saving or removing flushes the storefront caches (model `saved` hook in AppServiceProvider).
 */
class AdminCategoryImageController extends Controller
{
    public function storeCategory(Request $request, CategoryImages $images, int $id)
    {
        return $this->store($request, $images, Category::findOrFail($id), 'categories');
    }

    public function destroyCategory(CategoryImages $images, int $id)
    {
        return $this->destroy($images, Category::findOrFail($id), 'categories');
    }

    public function storeSubcategory(Request $request, CategoryImages $images, int $id)
    {
        return $this->store($request, $images, Subcategory::findOrFail($id), 'subcategories');
    }

    public function destroySubcategory(CategoryImages $images, int $id)
    {
        return $this->destroy($images, Subcategory::findOrFail($id), 'subcategories');
    }

    private function store(Request $request, CategoryImages $images, Model $model, string $kind)
    {
        $request->validate(['image' => 'required|image|mimes:jpg,jpeg,png,webp|max:4096']);

        $old = $model->image;
        $model->image = $request->file('image')->store('category-images', 'public');
        $model->save();
        $this->deleteFile($old);

        return response()->json(['success' => true, 'data' => $images->preview($kind, (int) $model->id)]);
    }

    private function destroy(CategoryImages $images, Model $model, string $kind)
    {
        $old = $model->image;
        $model->image = null;
        $model->save();
        $this->deleteFile($old);

        return response()->json(['success' => true, 'data' => $images->preview($kind, (int) $model->id)]);
    }

    private function deleteFile(?string $path): void
    {
        if ($path && !preg_match('#^https?://#', $path)) Storage::disk('public')->delete($path);
    }
}
