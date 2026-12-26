<?php
declare(strict_types=1);
/** @var string $title */
$title = $title ?? 'Message Jar';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> — Message Jar</title>
<link rel="stylesheet" href="/assets/css/style.css?v=<?= asset_v('/assets/css/style.css') ?>">
<link rel="manifest" href="/manifest.php">
<meta name="theme-color" content="#e75480">
<link rel="icon" href="/favicon.ico?v=<?= asset_v('/favicon.ico') ?>" sizes="any">
<link rel="apple-touch-icon" href="/apple-touch-icon.png?v=<?= asset_v('/apple-touch-icon.png') ?>">
</head>
<body>