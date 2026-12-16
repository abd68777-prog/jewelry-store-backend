<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create or update a collection (FR-CAT-02).
 */
class SaveCollectionRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $collection = $this->route('collection');
        $presence = $collection === null ? 'required' : 'sometimes';

        return [
            'name_ar' => [$presence, 'string', 'max:150'],
            'name_en' => [$presence, 'string', 'max:150'],
            'slug_ar' => ['sometimes', 'nullable', 'string', 'max:180', Rule::unique('collections', 'slug_ar')->ignore($collection)],
            'slug_en' => ['sometimes', 'nullable', 'string', 'max:180', Rule::unique('collections', 'slug_en')->ignore($collection)],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'show_on_home' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'seo_title_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_description_ar' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_description_en' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
