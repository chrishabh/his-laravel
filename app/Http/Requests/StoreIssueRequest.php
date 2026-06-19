<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreIssueRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            // Type string key matching issue_types.type (e.g. medical_problem, allergy, medication)
            'type'           => 'required|string',
            // Title: CID JSON objects separated by ';' OR plain text
            'title'          => 'required|string|max:255',
            // Diagnosis: same CID format or plain code strings
            'diagnosis'      => 'nullable|string',
            // Dates: dd/mm/yyyy (OpenEMR date-picker format)
            'begin_date'     => 'nullable|string',
            'end_date'       => 'nullable|string',
            // Occurrence: list_options key from 'occurrence' list
            'occurrence'     => 'nullable|string',
            // Classification: 0=Unknown/NA, 1=Trauma, 2=Overuse
            'classification' => 'nullable|integer|in:0,1,2',
            // Outcome: list_options key from 'outcome' list
            'outcome'        => 'nullable|string',
            'destination'    => 'nullable|string|max:255',
            // Reaction: pipe-separated values; 'other_reaction_text' sentinel triggers free-text
            'reaction'       => 'nullable|string',
            'reaction_other' => 'nullable|string',
            // Severity: list_options key from 'severity_ccda' (allergy only)
            'severity_al'    => 'nullable|string',
            'comments'       => 'nullable|string',
            'referredby'     => 'nullable|string|max:255',
            // Football/injury fields
            'reinjury_id'    => 'nullable|string',
            'injury_grade'   => 'nullable|string',
            'injury_part'    => 'nullable|string',
            'injury_type'    => 'nullable|string',
            // thisenc — encounter to link on save
            'encounter'      => 'nullable|integer|min:1',
        ];
    }
}
