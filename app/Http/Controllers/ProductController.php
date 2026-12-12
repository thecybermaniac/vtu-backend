<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    /** GET /products?service=data&provider=mtn */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'service'  => ['required', 'in:data,tv'],
            'provider' => ['nullable', 'string', 'max:50'],
        ]);

        $products = Product::query()
            ->where('service', $request->query('service'))
            ->when($request->filled('provider'), fn ($q) => $q->where('provider', strtolower($request->query('provider'))))
            ->where('active', true)
            ->orderBy('provider')->orderBy('price_kobo')
            ->get(['id', 'service', 'provider', 'vendor_code', 'name', 'category', 'validity', 'price_kobo', 'list_price_kobo']);

        return response()->json(['success' => true, 'products' => $products]);
    }
}
