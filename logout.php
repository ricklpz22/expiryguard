<?php
require __DIR__ . '/includes/db.php';
session_destroy();
redirect('/login.php');
