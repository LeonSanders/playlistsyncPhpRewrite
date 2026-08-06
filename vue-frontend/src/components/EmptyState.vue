<script setup lang="ts">
defineProps<{
  msg: string
  action: string
}>()

const emit = defineEmits<{ (e: 'action'): void }>()
</script>

<template>
  <div class="empty-state">
    <p>{{ msg }}</p>
    <button class="btn btn-primary" @click="emit('action')">{{ action }}</button>
  </div>
</template>
