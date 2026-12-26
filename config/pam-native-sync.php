<?php
declare(strict_types=1);
return ['path'=>'pam-native/sync','middleware'=>['api','auth:sanctum','throttle:60,1'],'max_operations'=>100,'max_pull'=>500,'max_payload_bytes'=>65_536,'cursor_key'=>env('APP_KEY'),'accept_unbound_cursors'=>true,'retention_days'=>30];
