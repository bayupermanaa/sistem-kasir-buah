<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Models\Category;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\Unit;
use App\Services\StockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class ProductController extends Controller
{
    public function __construct(private readonly StockService $stockService)
    {
    }

    public function index(Request $request): View
    {
        $products = Product::with(['category', 'unit'])
            ->when($request->string('search')->toString(), function ($query, $search): void {
                $query->where(function ($subQuery) use ($search): void {
                    $subQuery->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('category_id'), function ($query) use ($request): void {
                $query->where('category_id', $request->integer('category_id'));
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $categories = Category::orderBy('name')->get();

        return view('products.index', compact('products', 'categories'));
    }

    public function create(): View
    {
        return view('products.create', [
            'categories' => Category::orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
        ]);
    }

    public function store(StoreProductRequest $request): RedirectResponse
    {
        $imagePath = null;

        try {
            if ($request->hasFile('image')) {
                $imagePath = $this->storeProductImage($request->file('image'));
            }

            DB::transaction(function () use ($request, $imagePath): void {
                $category = Category::query()->findOrFail($request->integer('category_id'));

                $product = Product::create([
                    'category_id' => $request->integer('category_id'),
                    'unit_id' => $request->integer('unit_id'),
                    'code' => Product::generateAutoCode($category),
                    'name' => $request->name,
                    'description' => $request->description,
                    'image' => $imagePath,
                    'purchase_price' => $request->purchase_price,
                    'selling_price' => $request->selling_price,
                    'is_active' => $request->boolean('is_active'),
                ]);

                $this->stockService->initializeProductStocks($product);
            });

            return redirect()->route('products.index')->with('success', 'Produk berhasil ditambahkan.');
        } catch (Throwable $throwable) {
            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }

            throw $throwable;
        }
    }

    public function edit(Product $product): View
    {
        return view('products.edit', [
            'product' => $product,
            'categories' => Category::orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
        ]);
    }

    public function update(UpdateProductRequest $request, Product $product): RedirectResponse
    {
        $imagePath = $product->image;

        if ($request->hasFile('image')) {
            $imagePath = $this->storeProductImage($request->file('image'));
        }

        $product->update([
            'category_id' => $request->integer('category_id'),
            'unit_id' => $request->integer('unit_id'),
            'code' => $product->code,
            'name' => $request->name,
            'description' => $request->description,
            'image' => $imagePath,
            'purchase_price' => $request->purchase_price,
            'selling_price' => $request->selling_price,
            'is_active' => $request->boolean('is_active'),
        ]);

        return redirect()->route('products.index')->with('success', 'Produk berhasil diperbarui.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        DB::transaction(function () use ($product): void {
            OutletProductStock::where('product_id', $product->id)->delete();
            $product->delete();
        });

        return redirect()->route('products.index')->with('success', 'Produk berhasil dihapus.');
    }

    private function storeProductImage(UploadedFile $file): string
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $fileName = Str::uuid()->toString().'.'.$extension;
        $storedPath = $file->storeAs('products', $fileName, 'public');
        if (! $storedPath) {
            throw new \RuntimeException('Gambar produk gagal disimpan.');
        }

        return $storedPath;
    }
}
