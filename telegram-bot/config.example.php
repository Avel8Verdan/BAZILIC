<?php

// Copy to ~/bazilic-telegram/.bazilic-telegram/config.php, outside public_html.
return [
    'token' => '',
    'bot_username' => 'Bazismrbot', // Without @.
    'webhook_url' => 'https://telegram.bazilic63.ru/webhook.php',
    'webhook_secret' => '', // Generate independently with openssl rand -hex 32.
    'admin_chat_id' => '',
    'admin_user_id' => '',
    'admin_user_ids' => [], // Optional list of additional authorized operator Telegram user IDs.
    'channel_id' => null, // Optional for the private bot mode.
    'channel_dm_chat_id' => null, // Only the verified direct-messages chat of this channel.
];
