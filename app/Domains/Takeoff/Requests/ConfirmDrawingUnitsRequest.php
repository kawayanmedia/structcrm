<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Requests;

use App\Domains\Takeoff\Models\Drawing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ConfirmDrawingUnitsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $drawing = $this->route('drawing');

        return $drawing instanceof Drawing && ($this->user()?->can('view', $drawing) ?? false);
    }

    public function rules(): array
    {
        return [
            'unit' => ['required', 'string', 'in:in,ft,mi,mm,cm,m,km,microin,mil,yd,angstrom,nm,micron,dm,dam,hm,gm,au,ly,pc,custom'],
            'unit_label' => ['required_if:unit,custom', 'nullable', 'string', 'max:60'],
            'metres_per_unit' => ['required', 'numeric', 'gt:0', 'lte:1.0e18'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $scale = $this->input('metres_per_unit');
                if (is_numeric($scale) && ! is_finite((float) $scale)) {
                    $validator->errors()->add('metres_per_unit', 'The unit scale must be a finite number.');
                }
            },
        ];
    }
}
