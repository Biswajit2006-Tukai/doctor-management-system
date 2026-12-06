<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}
?>
<div class="medical-bg-layer no-print" aria-hidden="true">
    <div class="medical-bg-gradient"></div>

    <!-- Subtle ECG / Heartbeat Waveform -->
    <svg class="medical-ecg-svg" viewBox="0 0 1200 140" fill="none" preserveAspectRatio="none">
        <path
            class="ecg-line"
            d="M0 78 H210 L236 78 L250 42 L268 112 L286 20 L306 98 L322 78 H560 L586 78 L600 44 L618 110 L636 24 L654 96 L670 78 H920 L946 78 L960 44 L978 108 L996 26 L1014 96 L1030 78 H1200"
            stroke="currentColor"
            stroke-width="2.2"
            stroke-linecap="round"
            stroke-linejoin="round"
        />
    </svg>

    <!-- Animated Stethoscope Outline -->
    <svg class="medical-float-svg medical-stethoscope" viewBox="0 0 120 120" fill="none">
        <path d="M36 20 V48 C36 63 47 74 60 74 C73 74 84 63 84 48 V20" stroke="currentColor" stroke-width="4" stroke-linecap="round"/>
        <circle cx="36" cy="18" r="4" fill="currentColor"/>
        <circle cx="84" cy="18" r="4" fill="currentColor"/>
        <path d="M60 74 V90 C60 100 68 106 78 106 C88 106 94 98 94 88 V76" stroke="currentColor" stroke-width="4" stroke-linecap="round"/>
        <circle cx="94" cy="68" r="9" stroke="currentColor" stroke-width="4"/>
        <circle cx="94" cy="68" r="3.5" fill="currentColor"/>
    </svg>

    <!-- Minimal Doctor / Medical Shield Outline -->
    <svg class="medical-float-svg medical-doctor-outline" viewBox="0 0 120 120" fill="none">
        <circle cx="60" cy="36" r="16" stroke="currentColor" stroke-width="3.5"/>
        <path d="M28 98 C28 76 42 64 60 64 C78 64 92 76 92 98" stroke="currentColor" stroke-width="3.5" stroke-linecap="round"/>
        <path d="M48 68 V84 M72 68 V84 M60 76 V92 M52 84 H68" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>
    </svg>

    <!-- Medical Cross Symbols -->
    <svg class="medical-float-svg medical-cross-1" viewBox="0 0 48 48" fill="none">
        <path d="M20 8 H28 V20 H40 V28 H28 V40 H20 V28 H8 V20 H20 Z" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round"/>
    </svg>

    <svg class="medical-float-svg medical-cross-2" viewBox="0 0 48 48" fill="none">
        <path d="M20 8 H28 V20 H40 V28 H28 V40 H20 V28 H8 V20 H20 Z" fill="currentColor" fill-opacity="0.22"/>
    </svg>

    <!-- Soft Floating Healthcare Pulse Icon -->
    <svg class="medical-float-svg medical-heart" viewBox="0 0 64 64" fill="none">
        <path d="M32 54 C32 54 10 40 10 23 C10 15 16 10 23 10 C27.5 10 30.5 12.5 32 15.5 C33.5 12.5 36.5 10 41 10 C48 10 54 15 54 23 C54 40 32 54 32 54 Z" stroke="currentColor" stroke-width="2.8" stroke-linejoin="round"/>
        <path d="M18 28 H25 L28 22 L32 34 L36 25 L39 28 H46" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
</div>
