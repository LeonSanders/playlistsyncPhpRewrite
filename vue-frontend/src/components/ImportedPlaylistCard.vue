<script setup lang="ts">
import type { ImportedPlaylist } from '../types'

defineProps<{
  playlist: ImportedPlaylist
}>()

const emit = defineEmits<{ (e: 'clear'): void }>()
</script>

<template>
  <div class="imported-card">
    <div class="imported-header">
      <div class="pl-art">{{ playlist.name[0] }}</div>
      <div class="pl-info">
        <div class="pl-name">{{ playlist.name }}</div>
        <div class="pl-meta">{{ playlist.trackCount }} tracks · imported from URL</div>
      </div>
      <button class="unlink-btn" @click="emit('clear')">✕</button>
    </div>
    <div class="imported-tracks">
      <div v-for="(t, i) in playlist.tracks.slice(0, 5)" :key="t.id" class="track-item">
        <span class="track-num">{{ i + 1 }}</span>
        <div class="track-art"/>
        <div class="track-info">
          <div class="track-name">{{ t.name }}</div>
          <div class="track-artist">{{ t.artist }}</div>
        </div>
      </div>
      <div v-if="playlist.tracks.length > 5" style="padding: 6px 16px; font-size: 12px; color: var(--text-3);">
        +{{ playlist.tracks.length - 5 }} more tracks
      </div>
    </div>
  </div>
</template>
