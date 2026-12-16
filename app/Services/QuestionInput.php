<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class QuestionInput
{
    public static function read(Request $request): array
    {
        $data = $request->validate(['type' => 'required|in:single,multiple,boolean,text,numeric', 'text' => 'required|string|max:10000'], [
            'text.required' => 'Введите вопрос.', 'text.max' => 'Вопрос длиннее 10 000 символов.', 'type.in' => 'Выберите тип вопроса.',
        ]);
        $type = $data['type'];
        $options = $key = $explanation = null;
        if ($type === 'numeric') {
            $number = $request->validate(['value' => ['required', 'string', 'max:200', 'regex:/^[+-]?[0-9]+(?:[.,][0-9]+)?$/D']], [
                'value.required' => 'Укажите правильное число.', 'value.regex' => 'Введите число без единиц измерения, например −2,5 (с обычным знаком минус).', 'value.max' => 'Допустимо до 200 символов.',
            ])['value'];
            [$whole,$fraction] = array_pad(explode('.', str_replace(',', '.', ltrim($number, '+-'))), 2, '');
            $fraction = rtrim($fraction, '0');
            $value = (ltrim($whole, '0') ?: '0').($fraction !== '' ? '.'.$fraction : '');
            $key = ['value' => ($value !== '0' && str_starts_with($number, '-') ? '-' : '').$value];
        } elseif ($type === 'text') {
            $explanation = $request->validate(['explanation' => 'nullable|string|max:10000'], ['explanation.max' => 'Эталон длиннее 10 000 символов.'])['explanation'] ?? null;
        } else {
            $options = $type === 'boolean' ? ['Верно', 'Неверно'] : $request->validate([
                'options' => 'required|array|list|min:2', 'options.*' => 'required|string|max:2000|distinct:ignore_case',
            ], ['options.min' => 'Добавьте не менее двух вариантов.', 'options.*.required' => 'Заполните все варианты.', 'options.*.distinct' => 'Варианты не должны повторяться.', 'options.*.max' => 'Вариант длиннее 2 000 символов.'])['options'];
            $correct = $request->validate(['correct' => 'required|array|list|min:1', 'correct.*' => 'integer|distinct|min:0|max:'.(count($options) - 1)], [
                'correct.required' => 'Укажите правильный ответ.', 'correct.*.max' => 'Выберите существующий вариант.',
            ])['correct'];
            if ($type !== 'multiple' && count($correct) !== 1) {
                throw ValidationException::withMessages(['correct' => 'Выберите один правильный ответ.']);
            }
            $key = ['indices' => array_map('intval', $correct)];
        }

        return $data + ['options_json' => $options, 'key_json' => $key, 'explanation' => $explanation];
    }
}
