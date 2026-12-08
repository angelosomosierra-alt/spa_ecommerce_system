<?php
require_once '../config.php';
require_once __DIR__ . '/_needs_attention.php';

redirect_if_not_admin();

header('Content-Type: text/html; charset=utf-8');
echo render_needs_attention_html($conn);
