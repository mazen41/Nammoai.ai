<?php

namespace App\Extensions\Chatbot\System\Http\Requests\Train;

use App\Extensions\Chatbot\System\Models\Chatbot;
use Illuminate\Foundation\Http\FormRequest;

class QaRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'id'         => 'required|exists:' . (new Chatbot)->getTable() . ',id',
            'embedding_id' => ['nullable', 'integer'],
            'question'   => ['required', 'string'],
            'answer'     => ['required', 'string'],
        ];
    }
}
