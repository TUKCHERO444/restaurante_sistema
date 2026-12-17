<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizaBooleanos;
use Illuminate\Foundation\Http\FormRequest;

class CategoriaFormRequest extends FormRequest
{
    use NormalizaBooleanos;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizarBooleanos(['activo']);
    }

    public function rules(): array
    {
        $rules = [
            'nombre' => 'required|string|max:255',
            'imagen' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'activo' => 'boolean',
        ];

        return $rules;
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre de la categoría es obligatorio.',
            'nombre.max' => 'El nombre no puede exceder 255 caracteres.',
            'imagen.image' => 'El archivo debe ser una imagen.',
            'imagen.mimes' => 'La imagen debe ser JPG, JPEG o PNG.',
            'imagen.max' => 'La imagen no puede exceder 2MB.',
        ];
    }
}
