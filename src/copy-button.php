<?php

declare(strict_types=1);

// The template of the copy button of the pages of Quasar (the component home-copy-button of assets/copy-button.js).
?>
<template id="copy-button-template">
    <q-btn flat round dense size="sm" color="teal-3" :aria-label="label" title="コピー" @click="copy">
        <svg viewBox="0 0 20 20" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
            <rect x="7" y="7" width="10" height="10" rx="1.5"></rect>
            <path d="M5 13H4.5A1.5 1.5 0 0 1 3 11.5v-7A1.5 1.5 0 0 1 4.5 3h7A1.5 1.5 0 0 1 13 4.5V5"></path>
        </svg>
    </q-btn>
</template>