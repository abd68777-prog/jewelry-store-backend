<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Models\Category;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create or update a category of the two-level tree (FR-CAT-01, FR-CAT-17).
 */
class SaveCategoryRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $category = $this->route('category');
        $presence = $category === null ? 'required' : 'sometimes';

        return [
            'parent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')->whereNull('parent_id'), $this->twoLevelRule($category)],
            'name_ar' => [$presence, 'string', 'max:150'],
            'name_en' => [$presence, 'string', 'max:150'],
            'slug_ar' => ['sometimes', 'nullable', 'string', 'max:180', Rule::unique('categories', 'slug_ar')->ignore($category)],
            'slug_en' => ['sometimes', 'nullable', 'string', 'max:180', Rule::unique('categories', 'slug_en')->ignore($category)],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
            'seo_title_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_description_ar' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_description_en' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * The tree has two levels only: a category cannot be its own parent, and a category with
     * subcategories cannot become a subcategory.
     */
    private function twoLevelRule(?Category $category): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($category): void {
            if ($category === null || $value === null) {
                return;
            }

            if ((int) $value === $category->id || $category->children()->exists()) {
                $fail(__('Categories can only be two levels deep.'));
            }
        };
    }
}
