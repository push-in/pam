<script setup lang="ts">
import { RouterLink } from 'vue-router';
import { t } from '../i18n';
import { pageTitle } from '../state';

pageTitle.value = t('not_found');
</script>

<template>
    <section class="na-page">
        <p>{{ t('not_found') }}</p>
        <RouterLink to="/">{{ t('back') }}</RouterLink>
    </section>
</template>
