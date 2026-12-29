<?php

namespace App\Modules\Setup\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Setup\Models\FoodCategory;
use App\Modules\Setup\Requests\FoodCategoryIndexRequest;
use App\Modules\Setup\Requests\FoodCategoryRequest;
use App\Modules\Setup\Resources\FoodCategoryResource;
use App\Modules\Setup\Services\FoodCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FoodCategoryController extends Controller
{
    public function __construct(private readonly FoodCategoryService $categories) {}

    public function index(FoodCategoryIndexRequest $request): AnonymousResourceCollection
    {
        return FoodCategoryResource::collection($this->categories->paginate($request->validated()));
    }

    public function store(FoodCategoryRequest $request): FoodCategoryResource
    {
        return new FoodCategoryResource($this->categories->create($request->validated()));
    }

    public function show(FoodCategory $foodCategory): FoodCategoryResource
    {
        return new FoodCategoryResource($foodCategory);
    }

    public function update(FoodCategoryRequest $request, FoodCategory $foodCategory): FoodCategoryResource
    {
        return new FoodCategoryResource($this->categories->update($foodCategory, $request->validated()));
    }

    public function toggleStatus(FoodCategory $foodCategory): FoodCategoryResource
    {
        return new FoodCategoryResource($this->categories->toggleStatus($foodCategory));
    }

    public function destroy(FoodCategory $foodCategory): JsonResponse
    {
        $this->categories->delete($foodCategory);

        return response()->json(['message' => 'Food category deleted successfully.']);
    }
}
