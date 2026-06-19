<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateIssueRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'type'           => 'sometimes|string',
            'title'          => 'required|string|max:255',
            'diagnosis'      => 'nullable|string',
            'begin_date'     => 'nullable|string',
            'end_date'       => 'nullable|string',
            'occurrence'     => 'nullable|string',
            'classification' => 'nullable|integer|in:0,1,2',
            'outcome'        => 'nullable|string',
            'destination'    => 'nullable|string|max:255',
            'reaction'       => 'nullable|string',
            'reaction_other' => 'nullable|string',
            'severity_al'    => 'nullable|string',
            'comments'       => 'nullable|string',
            'referredby'     => 'nullable|string|max:255',
            'reinjury_id'    => 'nullable|string',
            'injury_grade'   => 'nullable|string',
            'injury_part'    => 'nullable|string',
            'injury_type'    => 'nullable|string',
            'encounter'      => 'nullable|integer|min:1',
        ];
    }
}
