<?php

return [
    'version' => '0.9.0',
    'defaults' => [
        'sales_tax_bps' => 1500,
        'secondary_tax_bps' => 0,
        'prices_include_tax' => true,
        'service_charge_bps' => 0,
        'tax_on_service' => true,
        'inventory_deduct_on' => 'preparing',
        'inventory_allow_negative' => true,
        'allow_guest_session' => false,
        'session_minutes' => 180,
        'google_review_url' => null,
        'public_base_url' => env('APP_URL', 'http://localhost'),
        'loyalty_points_per_100_rupees' => 1,
        'invoice_prefix' => 'INV',
        'order_prefix' => 'ORD',
        'wifi_ssid' => null,
        'wifi_password' => null,
        'groq_model' => 'llama-3.3-70b-versatile',
        'groq_timeout_seconds' => 8,
        'menu_authority' => 'branch',
        'fiscal_endpoint' => null,
        'fiscal_warning_acknowledged' => false,
    ],
];
