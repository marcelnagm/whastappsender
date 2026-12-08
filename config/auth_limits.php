<?php

return [
    // failed or successful sign-in attempts allowed per minute for one account from one address, and for one address overall
    'login_per_minute' => (int) env('LOGIN_PER_MINUTE', 6),
    'login_per_ip' => (int) env('LOGIN_PER_IP', 30),
    // public sign-ups per hour from one address
    'register_per_hour' => (int) env('REGISTER_PER_HOUR', 10),
    // payment-gateway callbacks per minute from one address
    'payment_webhooks_per_minute' => (int) env('PAYMENT_WEBHOOKS_PER_MINUTE', 300),
    // forgot-password requests (and reset submissions) per hour for one address+account, and for one address overall
    'password_reset_per_hour' => (int) env('PASSWORD_RESET_PER_HOUR', 5),
    'password_reset_per_ip' => (int) env('PASSWORD_RESET_PER_IP', 20),
];
