<script setup lang="ts">
import type { Playlist } from '../types'

defineProps<{
  playlist: Playlist
  selected: boolean
  accent: string
}>()

const emit = defineEmits<{ (e: 'select'): void }>()
</script>

<template>
  <div class="playlist-row" :class="`${selected ? 'selected selected-' + accent : ''}`" @click="emit('select')">
    <div class="pl-art">{{ playlist.name[0] }}</div>
    <div class="pl-info">
      <div class="pl-name">{{ playlist.name }}</div>
      <div class="pl-meta">{{ playlist.trackCount }} tracks</div>
    </div>
    <div class="sync-dot" :class="playlist.isMapped ? 'sync-dot-on' : 'sync-dot-off'"/>
  </div>
</template>
