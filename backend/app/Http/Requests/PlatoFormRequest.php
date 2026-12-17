<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizaBooleanos;
use Illuminate\Foundation\Http\FormRequest;

class PlatoFormRequest extends FormRequest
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
        return [
            'categoria_id' => 'nullable|exists:categorias,id',
            'nombre' => 'required|string|max:255',
            'precio_venta' => 'required|numeric|min:0|max:999999.99',
            'imagen' => 'nullable|image|mimes:jpeg,jpg,png|max:2048',
            'activo' => 'boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'categoria_id.exists' => 'La categoría seleccionada no existe.',
            'nombre.required' => 'El nombre del plato es obligatorio.',
            'precio_venta.required' => 'El precio de venta es obligatorio.',
            'precio_venta.min' => 'El precio de venta no puede ser negativo.',
            'imagen.image' => 'El archivo debe ser una imagen.',
            'imagen.mimes' => 'La imagen debe ser JPG, JPEG o PNG.',
            'imagen.max' => 'La imagen no puede exceder 2MB.',
        ];
    }
}
