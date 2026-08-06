<script setup lang="ts">
import { ref, reactive, computed, onMounted } from 'vue'
import { api } from './api'
import type { ConnectionStatus, Playlist, TrackSyncStatus, Mapping, SyncResult, ImportedPlaylist } from './types'
import PlaylistRow from './components/PlaylistRow.vue'
import ImportedPlaylistCard from './components/ImportedPlaylistCard.vue'
import EmptyState from './components/EmptyState.vue'

type Service = 'spotify' | 'tidal'
type PanelLayout = { left: Service; right: Service }

const status = ref<ConnectionStatus | null>(null)
const spotifyPlaylists = ref<Playlist[]>([])
const tidalPlaylists = ref<Playlist[]>([])
const mappings = ref<Mapping[]>([])
const layout = reactive<PanelLayout>({ left: 'spotify', right: 'tidal' })
const selectedLeft = ref<Playlist | null>(null)
const selectedRight = ref<Playlist | null>(null)
const importedPlaylist = ref<ImportedPlaylist | null>(null)
const urlInput = ref('')
const urlLoading = ref(false)
const trackStatus = ref<TrackSyncStatus[]>([])
const syncing = ref(false)
const syncResult = ref<SyncResult | null>(null)
const autoSync = ref(true)
const searchLeft = ref('')
const searchRight = ref('')
const activeMapping = ref<Mapping | null>(null)
const toast = ref<{ msg: string; type: 'success' | 'error' } | null>(null)
const confirmDisconnect = ref<string | null>(null)

const showToast = (msg: string, type: 'success' | 'error' = 'success') => {
  toast.value = { msg, type }
  setTimeout(() => (toast.value = null), 4000)
}

const cap = (s: string) => s.charAt(0).toUpperCase() + s.slice(1)

const loadAll = async () => {
  try {
    const s = await api.auth.status()
    status.value = s
    const m = await api.sync.getMappings()
    mappings.value = m
    if (s.tidal.connected && !s.spotify.connected) {
      layout.left = 'tidal'
      layout.right = 'spotify'
    } else {
      layout.left = 'spotify'
      layout.right = 'tidal'
    }
    if (s.spotify.connected) spotifyPlaylists.value = await api.playlists.getSpotify()
    if (s.tidal.connected) tidalPlaylists.value = await api.playlists.getTidal()
  } catch (e) { console.error(e) }
}

onMounted(() => {
  loadAll()
  const params = new URLSearchParams(window.location.search)
  if (params.has('spotify')) { showToast('Spotify connected!'); window.history.replaceState({}, '', '/') }
  if (params.has('tidal')) { showToast('Tidal connected!'); window.history.replaceState({}, '', '/') }
})

const leftPlaylists = computed(() => (layout.left === 'spotify' ? spotifyPlaylists.value : tidalPlaylists.value))
const rightPlaylists = computed(() => (layout.right === 'spotify' ? spotifyPlaylists.value : tidalPlaylists.value))
const leftConnected = computed(() => status.value?.[layout.left]?.connected ?? false)
const rightConnected = computed(() => status.value?.[layout.right]?.connected ?? false)

const importTargetService = computed<Service | null>(() =>
  importedPlaylist.value ? (importedPlaylist.value.service === 'spotify' ? 'tidal' : 'spotify') : null)
const importTargetPlaylist = computed<Playlist | null>(() => {
  if (!importTargetService.value) return null
  return importTargetService.value === layout.left ? selectedLeft.value : selectedRight.value
})
const importTargetConnected = computed(() =>
  importTargetService.value ? (status.value?.[importTargetService.value]?.connected ?? false) : false)

const filteredLeft = computed(() =>
  leftPlaylists.value.filter(p => p.name.toLowerCase().includes(searchLeft.value.toLowerCase())))
const filteredRight = computed(() =>
  rightPlaylists.value.filter(p => p.name.toLowerCase().includes(searchRight.value.toLowerCase())))
const synced = computed(() => trackStatus.value.filter(t => t.status === 'synced').length)
const missing = computed(() => trackStatus.value.filter(t => t.status === 'missing').length)
const newTracks = computed(() => trackStatus.value.filter(t => t.status === 'new').length)
const syncEnabled = computed(() =>
  (!!importedPlaylist.value && importTargetConnected.value)
  || (!importedPlaylist.value && (!!activeMapping.value || (selectedLeft.value && selectedRight.value)))
)

const findMappingPair = (left: Playlist, right: Playlist) =>
  mappings.value.find(m =>
    (m.sourcePlaylistId === left.id && m.targetPlaylistId === right.id)
    || (m.sourcePlaylistId === right.id && m.targetPlaylistId === left.id)
  ) ?? null

const bottomMeta = computed(() => {
  if (importedPlaylist.value) {
    if (!importTargetConnected.value) return `Connect ${cap(importTargetService.value ?? '')} to sync this playlist`
    if (importTargetPlaylist.value) return `Will sync into "${importTargetPlaylist.value.name}" — or leave empty to create a new playlist`
    return `Select a ${cap(importTargetService.value ?? '')} playlist, or sync now to create one automatically`
  }
  if (activeMapping.value?.lastSyncedAt) return `Last synced ${new Date(activeMapping.value.lastSyncedAt).toLocaleString()}${activeMapping.value.autoSync ? ' · auto-polling hourly' : ''}`
  if (activeMapping.value) return 'Never synced'
  return 'No mapping selected'
})

const connectLeft = () => (layout.left === 'spotify' ? api.auth.spotifyLogin() : api.auth.tidalLogin())
const connectRight = () => (layout.right === 'spotify' ? api.auth.spotifyLogin() : api.auth.tidalLogin())

const swapLayout = () => {
  const tmp = layout.left
  layout.left = layout.right
  layout.right = tmp
}

const selectLeft = async (pl: Playlist) => {
  selectedLeft.value = pl
  syncResult.value = null
  trackStatus.value = []
  let existing = mappings.value.find(m => m.sourcePlaylistId === pl.id || m.targetPlaylistId === pl.id)
  if (!existing && selectedRight.value) {
    existing = findMappingPair(pl, selectedRight.value)
  }
  activeMapping.value = existing ?? null
  if (existing) {
    autoSync.value = existing.autoSync
    const s = await api.sync.getStatus(existing.id)
    trackStatus.value = s
    const rightId = layout.left === 'spotify' ? existing.targetPlaylistId : existing.sourcePlaylistId
    selectedRight.value = rightPlaylists.value.find(p => p.id === rightId) ?? null
  }
}

const selectRight = async (pl: Playlist) => {
  selectedRight.value = pl
  syncResult.value = null
  trackStatus.value = []
  let existing = mappings.value.find(m => m.sourcePlaylistId === pl.id || m.targetPlaylistId === pl.id)
  if (!existing && selectedLeft.value) {
    existing = findMappingPair(selectedLeft.value, pl)
  }
  activeMapping.value = existing ?? null
  if (existing) {
    autoSync.value = existing.autoSync
    const s = await api.sync.getStatus(existing.id)
    trackStatus.value = s
    const leftId = layout.right === 'spotify' ? existing.targetPlaylistId : existing.sourcePlaylistId
    selectedLeft.value = leftPlaylists.value.find(p => p.id === leftId) ?? null
  }
}

const handleImportUrl = async () => {
  if (!urlInput.value.trim()) return
  urlLoading.value = true
  try {
    const result = await api.playlists.fromUrl(urlInput.value.trim())
    importedPlaylist.value = result
    selectedLeft.value = null
    selectedRight.value = null
    activeMapping.value = null
    trackStatus.value = []
    urlInput.value = ''
    showToast(`Loaded "${result.name}" — ${result.trackCount} tracks`)
  } catch (e: any) {
    showToast(e.message, 'error')
  } finally {
    urlLoading.value = false
  }
}

const handleSync = async () => {
  syncing.value = true
  syncResult.value = null
  try {
    if (importedPlaylist.value && importTargetService.value) {
      const result = await api.sync.syncFromTracks({
        sourceTracks: importedPlaylist.value.tracks,
        targetService: importTargetService.value,
        targetPlaylistId: importTargetPlaylist.value?.id ?? '',
        targetPlaylistName: importedPlaylist.value.name,
        direction: 'sourceToTarget',
      })
      syncResult.value = result
      if (result.success) {
        showToast(`Synced: +${result.tracksAdded} tracks${result.tracksSkipped ? `, ${result.tracksSkipped} skipped` : ''}`)
      } else {
        showToast(result.error ?? 'Sync failed', 'error')
      }
      return
    }
    if (!activeMapping.value) {
      if (!selectedLeft.value || !selectedRight.value) {
        return
      }

      const mappingId = await api.sync.createMapping({
        sourceService: layout.left,
        sourcePlaylistId: selectedLeft.value.id,
        targetService: layout.right,
        targetPlaylistId: selectedRight.value.id,
        direction: 'SourceToTarget',
        autoSync: autoSync.value,
      })

      const created: Mapping = {
        id: mappingId,
        sourceService: layout.left,
        sourcePlaylistId: selectedLeft.value.id,
        sourcePlaylistName: selectedLeft.value.name,
        targetService: layout.right,
        targetPlaylistId: selectedRight.value.id,
        targetPlaylistName: selectedRight.value.name,
        direction: 'SourceToTarget',
        autoSync: autoSync.value,
        lastSyncedAt: undefined,
        lastSyncStatus: 'never',
      }

      mappings.value.push(created)
      activeMapping.value = created
    }
    const result = await api.sync.triggerSync(activeMapping.value.id)
    syncResult.value = result
    if (result.success) {
      showToast(`Synced: +${result.tracksAdded} tracks${result.tracksSkipped ? `, ${result.tracksSkipped} skipped` : ''}`)
      const s = await api.sync.getStatus(activeMapping.value.id)
      trackStatus.value = s
      await loadAll()
    } else {
      showToast(result.error ?? 'Sync failed', 'error')
    }
  } catch (e: any) {
    showToast(e.message, 'error')
  } finally {
    syncing.value = false
  }
}

const toggleAutoSync = async () => {
  autoSync.value = !autoSync.value

  if (!activeMapping.value) {
    return
  }

  try {
    await api.sync.updateMapping(activeMapping.value.id, { autoSync: autoSync.value })
    activeMapping.value.autoSync = autoSync.value
    showToast(`Auto-sync ${autoSync.value ? 'enabled' : 'disabled'}`)
  } catch (e: any) {
    showToast(e.message, 'error')
    autoSync.value = !autoSync.value
  }
}

const handleDeleteMapping = async () => {
  if (!activeMapping.value) return
  await api.sync.deleteMapping(activeMapping.value.id)
  activeMapping.value = null
  trackStatus.value = []
  await loadAll()
  showToast('Mapping removed')
}

const handleDisconnect = async (service: string) => {
  await api.auth.disconnect(service)
  confirmDisconnect.value = null
  await loadAll()
  showToast(`${cap(service)} disconnected`)
}
</script>

<template>
  <div class="app">
    <div v-if="toast" class="toast" :class="`toast-${toast.type}`">{{ toast.msg }}</div>

    <div v-if="confirmDisconnect" class="confirm-overlay" @click="confirmDisconnect = null">
      <div class="confirm-dialog" @click.stop>
        <p>Disconnect {{ cap(confirmDisconnect) }}?</p>
        <p class="confirm-sub">Your sync mappings will be preserved.</p>
        <div class="confirm-actions">
          <button class="btn" @click="confirmDisconnect = null">Cancel</button>
          <button class="btn btn-danger" @click="handleDisconnect(confirmDisconnect)">Disconnect</button>
        </div>
      </div>
    </div>

    <header class="topbar">
      <span class="logo">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>
        </svg>
        playlistsync
      </span>
      <div class="auth-pills">
        <template v-if="status">
          <div v-if="status.spotify.connected" class="pill pill-connected" @click="confirmDisconnect = 'spotify'" title="Click to disconnect">
            <span class="dot dot-spotify"/>{{ status.spotify.displayName ?? 'Spotify' }}
          </div>
          <div v-else class="pill pill-disconnected" @click="api.auth.spotifyLogin()">
            <span class="dot dot-off"/>Connect Spotify
          </div>
          <div v-if="status.tidal.connected" class="pill pill-connected" @click="confirmDisconnect = 'tidal'" title="Click to disconnect">
            <span class="dot dot-tidal"/>{{ status.tidal.displayName ?? 'Tidal' }}
          </div>
          <div v-else class="pill pill-disconnected" @click="api.auth.tidalLogin()">
            <span class="dot dot-off"/>Connect Tidal
          </div>
        </template>
        <span v-else class="loading-text">Connecting…</span>
      </div>
    </header>

    <div class="url-bar">
      <input class="url-input"
        placeholder="Paste a public Spotify or Tidal playlist URL to sync without logging in…"
        v-model="urlInput"
        @keydown.enter="handleImportUrl()" />
      <button class="btn btn-primary" @click="handleImportUrl" :disabled="urlLoading || !urlInput.trim()">
        {{ urlLoading ? 'Loading…' : 'Import' }}
      </button>
    </div>

    <div v-if="importedPlaylist" class="import-bar" :class="importTargetConnected ? '' : 'import-bar-warn'">
      <span class="import-bar-icon">↓</span>
      <span>
        Imported <strong>{{ importedPlaylist.name }}</strong> from {{ cap(importedPlaylist.service) }}
        <template v-if="importTargetConnected">
          → will sync into {{ cap(importTargetService ?? '') }}<template v-if="importTargetPlaylist"> · "{{ importTargetPlaylist.name }}"</template><template v-else> · pick a target playlist</template>
        </template>
        <template v-else>
          — connect {{ cap(importTargetService ?? '') }} to sync
        </template>
      </span>
      <button class="unlink-btn" @click="importedPlaylist = null">✕</button>
    </div>

    <div class="main">
      <div class="panel">
        <div class="panel-header">
          <div class="panel-meta">
            <span class="panel-label">{{ importedPlaylist?.service === layout.left ? 'Imported' : 'Source' }}</span>
            <span class="service-name-row">
              <span class="dot" :class="`dot-${layout.left}`"/>
              <span>{{ cap(layout.left) }}</span>
              <span v-if="!leftConnected" class="not-logged-in-badge">not logged in</span>
            </span>
          </div>
          <input v-if="leftConnected" class="search-input" placeholder="Search playlists…" v-model="searchLeft" />
        </div>
        <div class="playlist-list">
          <ImportedPlaylistCard
            v-if="importedPlaylist?.service === layout.left"
            :playlist="importedPlaylist"
            @clear="importedPlaylist = null" />
          <EmptyState
            v-else-if="!leftConnected"
            :msg="`Connect ${cap(layout.left)} to see your playlists`"
            :action="`Connect ${cap(layout.left)}`"
            @action="connectLeft()" />
          <PlaylistRow
            v-for="p in filteredLeft"
            :key="p.id"
            :playlist="p"
            :selected="selectedLeft?.id === p.id"
            :accent="layout.left"
            @select="selectLeft(p)" />
        </div>
      </div>

      <div class="middle-col">
        <button class="dir-btn" @click="swapLayout" title="Swap panels">⇄</button>
        <button class="sync-orb" :class="`${syncing ? 'syncing' : ''} ${!syncEnabled ? 'disabled' : ''}`"
          @click="handleSync" :disabled="!syncEnabled || syncing" title="Sync now">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/>
            <path d="M21 3v5h-5"/>
            <path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/>
            <path d="M8 16H3v5"/>
          </svg>
        </button>
        <button class="auto-btn" :class="autoSync ? 'auto-on' : ''" @click="toggleAutoSync" title="Toggle auto-sync">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
          </svg>
        </button>
      </div>

      <div class="panel">
        <div class="panel-header">
          <div class="panel-meta">
            <span class="panel-label">{{ importedPlaylist?.service === layout.right ? 'Imported' : 'Target' }}</span>
            <span class="service-name-row">
              <span class="dot" :class="`dot-${layout.right}`"/>
              <span>{{ cap(layout.right) }}</span>
              <span v-if="!rightConnected" class="not-logged-in-badge">not logged in</span>
            </span>
          </div>
          <input v-if="rightConnected && !trackStatus.length" class="search-input" placeholder="Search playlists…" v-model="searchRight" />
          <div v-if="activeMapping && !importedPlaylist" class="mapping-bar">
            <span class="map-chip map-chip-sp">{{ selectedLeft?.name }}</span>
            <span class="map-arrow">↔</span>
            <span class="map-chip map-chip-ti">{{ selectedRight?.name }}</span>
            <button class="unlink-btn" @click="handleDeleteMapping">✕</button>
          </div>
          <div v-if="!activeMapping && !importedPlaylist" class="mapping-bar">
            <span class="hint-text">{{ selectedLeft ? '← Pick a target playlist' : '← Select a source first' }}</span>
          </div>
        </div>

        <div v-if="trackStatus.length > 0 && !importedPlaylist" class="track-list">
          <div class="track-stats">
            <span class="stat stat-synced">{{ synced }} synced</span>
            <span v-if="missing > 0" class="stat stat-missing">{{ missing }} not found</span>
            <span v-if="newTracks > 0" class="stat stat-new">{{ newTracks }} new</span>
          </div>
          <div v-for="(ts, i) in trackStatus" :key="ts.track.id" class="track-item">
            <span class="track-num">{{ i + 1 }}</span>
            <div class="track-art"/>
            <div class="track-info">
              <div class="track-name">{{ ts.track.name }}</div>
              <div class="track-artist">{{ ts.track.artist }}</div>
            </div>
            <span class="track-badge" :class="`badge-${ts.status}`">
              {{ ts.status === 'synced' ? 'synced' : ts.status === 'missing' ? 'not found' : 'new' }}
            </span>
          </div>
        </div>
        <ImportedPlaylistCard
          v-else-if="importedPlaylist?.service === layout.right"
          :playlist="importedPlaylist"
          @clear="importedPlaylist = null" />
        <div v-else class="playlist-list">
          <EmptyState
            v-if="!rightConnected"
            :msg="importedPlaylist
              ? `Connect ${cap(layout.right)} to sync the imported playlist into it`
              : `Connect ${cap(layout.right)} to see your playlists`"
            :action="`Connect ${cap(layout.right)}`"
            @action="connectRight()" />
          <PlaylistRow
            v-for="p in filteredRight"
            :key="p.id"
            :playlist="p"
            :selected="selectedRight?.id === p.id"
            :accent="layout.right"
            @select="selectRight(p)" />
        </div>
      </div>
    </div>

    <footer class="bottombar">
      <span class="sync-meta">{{ bottomMeta }}</span>
      <span v-if="syncResult && syncResult.unmatchedCount > 0" class="unmatched-note">{{ syncResult.unmatchedCount }} tracks couldn't be matched</span>
      <button class="btn btn-primary" @click="handleSync" :disabled="!syncEnabled || syncing">
        {{ syncing ? 'Syncing…' : 'Sync now' }}
      </button>
    </footer>
  </div>
</template>
