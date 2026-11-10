<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProductionBatchRequest;
use App\Http\Requests\StoreRecipeRequest;
use App\Models\ProductionBatch;
use App\Models\Product;
use App\Models\Recipe;
use App\Services\ProductionService;
use App\Services\SingleOutletService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ProductionController extends Controller
{
    public function __construct(private readonly ProductionService $productionService, private readonly SingleOutletService $singleOutletService) {}

    public function recipes(): View
    {
        $outlet = $this->singleOutletService->getDefaultOutlet();
        return view('production.recipes.index', ['recipes' => Recipe::query()->with(['finishedProduct.unit', 'items.ingredientProduct.unit'])->where('outlet_id', $outlet->id)->latest()->paginate(10)]);
    }

    public function createRecipe(): View
    {
        return view('production.recipes.form', ['recipe' => null, 'products' => Product::query()->active()->with('unit')->orderBy('name')->get()]);
    }

    public function storeRecipe(StoreRecipeRequest $request): RedirectResponse
    {
        $this->productionService->saveRecipe($request->user(), $request->validated());
        return redirect()->route('production.recipes.index')->with('success', 'Resep berhasil disimpan.');
    }

    public function editRecipe(Recipe $recipe): View
    {
        $this->ensureRecipe($recipe);
        return view('production.recipes.form', ['recipe' => $recipe->load('items'), 'products' => Product::query()->active()->with('unit')->orderBy('name')->get()]);
    }

    public function updateRecipe(StoreRecipeRequest $request, Recipe $recipe): RedirectResponse
    {
        $this->ensureRecipe($recipe);
        $this->productionService->saveRecipe($request->user(), $request->validated(), $recipe);
        return redirect()->route('production.recipes.index')->with('success', 'Resep berhasil diperbarui.');
    }

    public function destroyRecipe(Recipe $recipe, \Illuminate\Http\Request $request): RedirectResponse
    {
        $this->ensureRecipe($recipe);
        $this->productionService->deleteRecipe($request->user(), $recipe);

        return redirect()->route('production.recipes.index')->with('success', 'Resep berhasil dihapus.');
    }

    public function batches(): View
    {
        $outlet = $this->singleOutletService->getDefaultOutlet();
        return view('production.batches.index', ['batches' => ProductionBatch::query()->with(['recipe.finishedProduct.unit', 'creator'])->where('outlet_id', $outlet->id)->latest('production_date')->latest()->paginate(10)]);
    }

    public function createBatch(Recipe $recipe): View
    {
        $this->ensureRecipe($recipe);
        return view('production.batches.create', ['recipe' => $recipe->load(['finishedProduct.unit', 'items.ingredientProduct.unit']), 'idempotencyKey' => (string) Str::uuid()]);
    }

    public function storeBatch(StoreProductionBatchRequest $request, Recipe $recipe): RedirectResponse
    {
        $batch = $this->productionService->post($request->user(), $recipe, $request->validated());
        return redirect()->route('production.batches.show', $batch)->with('success', 'Batch produksi berhasil diposting.');
    }

    public function showBatch(ProductionBatch $productionBatch): View
    {
        $this->ensureBatch($productionBatch);
        return view('production.batches.show', ['batch' => $productionBatch->load(['recipe.finishedProduct.unit', 'items.product.unit', 'costs', 'creator'])]);
    }

    private function ensureRecipe(Recipe $recipe): void { abort_unless((int) $recipe->outlet_id === $this->singleOutletService->getDefaultOutletId(), 404); }
    private function ensureBatch(ProductionBatch $batch): void { abort_unless((int) $batch->outlet_id === $this->singleOutletService->getDefaultOutletId(), 404); }
}
