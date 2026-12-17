<?php

return [
    'groq_key' => env('TRIFOLD_GROQ_KEY'),
    'groq_model' => env('TRIFOLD_GROQ_MODEL', 'llama-3.3-70b-versatile'),
    'dining' => (bool) env('TRIFOLD_GROQ_DINING', false),
    'business' => (bool) env('TRIFOLD_GROQ_BUSINESS', false),
];
