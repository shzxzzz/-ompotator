<?php

return [
    'required' => 'Заполните поле «:attribute».',
    'string' => 'Поле «:attribute» должно содержать текст.',
    'email' => 'Укажите корректный email.',
    'unique' => 'Такое значение поля «:attribute» уже используется.',
    'confirmed' => 'Пароли не совпадают.',
    'max' => ['string' => 'Поле «:attribute» — не более :max символов.'],
    'min' => ['string' => 'Поле «:attribute» — не менее :min символов.'],
    'password' => ['mixed' => 'Пароль должен содержать строчные и заглавные буквы.', 'numbers' => 'Добавьте в пароль хотя бы одну цифру.'],
    'current_password' => 'Текущий пароль указан неверно.',
    'attributes' => ['name' => 'Имя', 'email' => 'Email', 'password' => 'Пароль', 'current_password' => 'Текущий пароль', 'q' => 'Поиск'],
];
