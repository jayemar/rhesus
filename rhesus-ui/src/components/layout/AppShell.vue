<template>
  <div class="app-shell" :class="{ 'sidebar-collapsed': sidebarCollapsed }">
    <!-- Top bar -->
    <header class="topbar">
      <button class="icon-btn" title="Toggle sidebar" @pointerdown="onIconBtnPointerDown" @click="toggleSidebar"><Menu :size="16" /></button>
      <span
        class="topbar-title"
        :class="{ 'topbar-title-link': canOpenFeedUrl }"
        :title="canOpenFeedUrl ? 'Open feed URL' : undefined"
        @click="openFeedUrl"
      >
        {{ feedsStore.selection?.title ?? 'Rhesus' }}
        <span v-if="feedsStore.selection && unreadCount > 0" class="topbar-unread">({{ unreadCount }})</span>
      </span>
      <div class="topbar-actions">
        <button
          v-if="feedsStore.selection"
          class="icon-btn"
          :class="{ active: showArticleSearch }"
          title="Search articles"
          @pointerdown="onIconBtnPointerDown"
          @click="showArticleSearch = !showArticleSearch"
        ><Search :size="16" /></button>
        <button class="icon-btn" title="Refresh" @pointerdown="onIconBtnPointerDown" @click="refresh"><RefreshCw :size="16" /></button>
        <button class="icon-btn" :title="themeLabel" @pointerdown="onIconBtnPointerDown" @click="toggleTheme">
          <Monitor v-if="settings.theme === 'system'" :size="16" />
          <Moon v-else-if="settings.theme === 'dark'" :size="16" />
          <Sun v-else :size="16" />
        </button>
        <button class="icon-btn" :title="isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen'" @pointerdown="onIconBtnPointerDown" @click="toggleFullscreen">
          <Minimize2 v-if="isFullscreen" :size="16" />
          <Maximize2 v-else :size="16" />
        </button>
        <button class="icon-btn" title="Settings" @pointerdown="onIconBtnPointerDown" @click="toggleSettings"><Settings :size="16" /></button>
        <button class="icon-btn" title="More options" @pointerdown="onIconBtnPointerDown" @click="openMoreMenu">
          <MoreVertical :size="16" />
        </button>
      </div>
    </header>

    <div v-if="showMoreMenu" class="more-menu-backdrop" @click="showMoreMenu = false" />
    <div v-if="showMoreMenu" class="more-menu-popup" :style="moreMenuStyle" @click.stop>
      <button v-if="feedsStore.selection" class="more-menu-option" @click="showMoreMenu = false; confirmMarkAll = true">
        <CheckCheck :size="14" /> Mark all as read
      </button>
      <button class="more-menu-option" @click="showMoreMenu = false; showAddFeedDialog = true">
        <Rss :size="14" /> Add feed
      </button>
      <button class="more-menu-option" @click="showMoreMenu = false; showSnoozedPanel = true">
        <AlarmClock :size="14" /> Snoozed
      </button>
      <button class="more-menu-option" @click="showMoreMenu = false; showSelfDestructPanel = true">
        <Flame :size="14" /> Self-destruct
      </button>
    </div>

    <AddFeedDialog v-if="showAddFeedDialog" @close="showAddFeedDialog = false" />

    <!-- Sidebar -->
    <aside class="sidebar">
      <a class="sidebar-brand" href="/" target="_blank" rel="noopener noreferrer" title="Open Rhesus in new tab">
        <img src="/favicon.svg" class="brand-icon" alt="" />
        <span class="brand-text">
          <span class="brand-name">Rhesus</span>
          <span class="brand-meta">v{{ appVersion }} &middot; {{ buildDate }}</span>
        </span>
      </a>
      <FeedTree @navigate="settings.sidebar_collapsed = true; closeFeedEditor(); showFilterManager = false" />
      <div class="sidebar-manage">
        <button
          class="sidebar-footer-btn"
          :class="{ active: showFeedEditor }"
          title="Manage feeds"
          @click="toggleFeedEditor"
        >
          <Rss :size="14" />
          <span>Manage feeds</span>
        </button>
        <button
          class="sidebar-footer-btn"
          :class="{ active: showFilterManager }"
          title="Manage filters"
          @click="toggleFilterManager"
        >
          <Filter :size="14" />
          <span>Manage filters</span>
        </button>
      </div>
      <div class="sidebar-footer">
        <button class="sidebar-footer-btn sidebar-footer-btn--signout" title="Sign out" @click="confirmLogout = true">
          <LogOut :size="14" />
          <span>Sign out</span>
        </button>
      </div>
    </aside>

    <!-- Main content -->
    <main class="main-content">
      <ArticleList :show-search="showArticleSearch" @copied="showCopyToast" @close-search="showArticleSearch = false" />
      <Transition name="overlay">
        <div
          v-if="showSettings"
          class="settings-overlay"
          :class="{ 'settings-overlay--over-reader': !!selectedArticle }"
          tabindex="-1"
          @vue:mounted="focusOverlay"
          @keydown.esc="showSettings = false"
        >
          <button class="settings-close" title="Close" @click="showSettings = false"><X :size="14" /></button>
          <SettingsPanel />
        </div>
      </Transition>
      <Transition name="overlay">
        <div
          v-if="showFeedEditor"
          class="settings-overlay"
          :class="{ 'settings-overlay--over-reader': !!selectedArticle }"
          tabindex="-1"
          @vue:mounted="focusOverlay"
          @keydown.esc="closeFeedEditor"
        >
          <button class="settings-close" title="Close" @click="closeFeedEditor"><X :size="14" /></button>
          <FeedEditor @open-feed="openFeedFromEditor" />
        </div>
      </Transition>
      <Transition name="overlay">
        <div
          v-if="showFilterManager"
          class="settings-overlay"
          :class="{ 'settings-overlay--over-reader': !!selectedArticle }"
          tabindex="-1"
          @vue:mounted="focusOverlay"
          @keydown.esc="showFilterManager = false"
        >
          <button class="settings-close" title="Close" @click="showFilterManager = false"><X :size="14" /></button>
          <FilterManager :initial-filter="filterManagerInitialFilter" />
        </div>
      </Transition>
      <Transition name="overlay">
        <div
          v-if="showSnoozedPanel"
          class="settings-overlay"
          :class="{ 'settings-overlay--over-reader': !!selectedArticle }"
          tabindex="-1"
          @vue:mounted="focusOverlay"
          @keydown.esc="showSnoozedPanel = false"
        >
          <button class="settings-close" title="Close" @click="showSnoozedPanel = false"><X :size="14" /></button>
          <SnoozedArticlesPanel @copied="showCopyToast" />
        </div>
      </Transition>
      <Transition name="overlay">
        <div
          v-if="showSelfDestructPanel"
          class="settings-overlay"
          :class="{ 'settings-overlay--over-reader': !!selectedArticle }"
          tabindex="-1"
          @vue:mounted="focusOverlay"
          @keydown.esc="showSelfDestructPanel = false"
        >
          <button class="settings-close" title="Close" @click="showSelfDestructPanel = false"><X :size="14" /></button>
          <SelfDestructPanel @copied="showCopyToast" />
        </div>
      </Transition>

      <Transition name="overlay">
        <div v-if="selectedArticle" ref="readerOverlayEl" class="reader-overlay" @keydown.esc="closeReader">
          <div class="reader-overlay-backdrop" @click="closeReader" />
          <div class="reader-overlay-panel">
            <div class="reader-progress-bar" :style="{ transform: `scaleX(${readerScrollProgress})` }" />
            <button class="reader-close" title="Close" @click="closeReader"><X :size="14" /></button>
            <div ref="readerScrollEl" class="reader-scroll" @scroll="onReaderScroll">
              <h1
                class="reader-title"
                @click="openTitleLink"
                @contextmenu.prevent
                @pointerdown="onTitlePointerDown"
                @pointerup="onTitlePointerUp"
                @pointermove="onTitlePointerMove"
                @pointercancel="onTitlePointerCancel"
              >{{ selectedArticle.title }}</h1>
              <div class="reader-meta">
                <span class="reader-meta-feed" @click="goToFeed(selectedArticle.feed_id)">{{ selectedArticle.feed_title }}</span>
                <span v-if="readerLinkDomain" class="reader-meta-domain" @click="openLinkDomain">{{ readerLinkDomain }}</span>
                <span
                  v-if="readerAuthor"
                  class="reader-meta-author"
                  @click="searchAuthor(readerAuthor, readerLinkDomain ?? selectedArticle.feed_title)"
                >{{ readerAuthor }}</span>
                <span>{{ formatArticleDate(readerDate) }}</span>
              </div>
              <ArticleReader ref="articleReaderRef" :article="selectedArticle" :scrolled="showScrollTop" @close="closeReader" @copied="showCopyToast" @scroll-to-top="scrollToTop" @create-filter-from-tags="onCreateFilterFromTags" @full-content-meta="onFullContentMeta" @edit-feed="deepLinkEditFeedId = $event" @manage-feeds="openManageFeedsPanel" />
            </div>
          </div>
        </div>
      </Transition>
    </main>

    <!-- Deep-linked feed edit (e.g. ?editFeed=<id> from the health report) -
         standalone, doesn't require Feed Management to be open -->
    <FeedEditDialog
      v-if="deepLinkEditFeedId"
      :feed-id="deepLinkEditFeedId"
      @close="closeDeepLinkEditFeed"
      @saved="feedsStore.loadTree()"
      @unsubscribed="closeDeepLinkEditFeed"
    />

    <!-- Copy toast -->
    <Transition name="toast">
      <div v-if="copyToast" class="copy-toast">{{ copyToast }}</div>
    </Transition>

    <!-- Mark all confirmation -->
    <ConfirmDialog
      v-if="confirmMarkAll"
      message="Mark all articles in this feed as read?"
      @confirm="markAll"
      @cancel="confirmMarkAll = false"
    />

    <!-- Sign out confirmation -->
    <ConfirmDialog
      v-if="confirmLogout"
      message="Sign out of Rhesus?"
      @confirm="logout"
      @cancel="confirmLogout = false"
    />
  </div>
</template>

<script setup lang="ts">
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import type { VNode } from 'vue'
import { Menu, CheckCheck, RefreshCw, Sun, Moon, Monitor, Settings, X, Rss, LogOut, Maximize2, Minimize2, Search, Filter, MoreVertical, AlarmClock, Flame } from 'lucide-vue-next'
import { useRoute, useRouter } from 'vue-router'
import { storeToRefs } from 'pinia'
import { useFeedsStore } from '@/stores/feeds'
import { useArticlesStore } from '@/stores/articles'
import { useSettingsStore } from '@/stores/settings'
import { useAuthStore } from '@/stores/auth'
import FeedTree from '@/components/feeds/FeedTree.vue'
import FeedEditor from '@/components/feeds/FeedEditor.vue'
import FeedEditDialog from '@/components/feeds/FeedEditDialog.vue'
import FilterManager from '@/components/filters/FilterManager.vue'
import AddFeedDialog from '@/components/feeds/AddFeedDialog.vue'
import ArticleList from '@/components/articles/ArticleList.vue'
import ArticleReader from '@/components/articles/ArticleReader.vue'
import SnoozedArticlesPanel from '@/components/articles/SnoozedArticlesPanel.vue'
import SelfDestructPanel from '@/components/articles/SelfDestructPanel.vue'
import SettingsPanel from '@/components/SettingsPanel.vue'
import ConfirmDialog from '@/components/ConfirmDialog.vue'
import { browserShowsNativeToast } from '@/utils/clipboard'
import { externalLinkDomain, originOf } from '@/utils/url'
import { blankRule, escapeRegExp } from '@/utils/filterDefaults'
import { anchorPopupStyle } from '@/utils/popup'
import { formatArticleDate } from '@/utils/date'
import type { ApiFeedTreeItem, ApiFilter, UiSettings } from '@/types/api'

const appVersion = __APP_VERSION__
const buildDate = __BUILD_DATE__

const route = useRoute()
const router = useRouter()
const feedsStore = useFeedsStore()
const articlesStore = useArticlesStore()
const settingsStore = useSettingsStore()
const { settings, loaded: settingsLoaded } = storeToRefs(settingsStore)
const { articles, selectedId } = storeToRefs(articlesStore)
const { selection, tree } = storeToRefs(feedsStore)

// The header shows feedsStore.selectedUnreadCount directly - see that
// store's doc comment for why this now lives there instead of being
// computed locally (it's shared with the sidebar row for the same
// selection, so there's only one place this logic can drift from itself).
const unreadCount = computed(() => feedsStore.selectedUnreadCount)

const authStore = useAuthStore()

const confirmMarkAll = ref(false)
const confirmLogout = ref(false)
const showSettings = ref(false)
const showFeedEditor = ref(false)
const showFilterManager = ref(false)
const showMoreMenu = ref(false)
const moreMenuStyle = ref<Record<string, string>>({})
const showAddFeedDialog = ref(false)
const showSnoozedPanel = ref(false)
const showSelfDestructPanel = ref(false)
const filterManagerInitialFilter = ref<Partial<ApiFilter> | null>(null)
const showArticleSearch = ref(false)
const copyToast = ref<string | null>(null)
const historyPushed = ref(false)
const feedEditorHistoryPushed = ref(false)
const sidebarCollapsed = computed(() => settings.value.sidebar_collapsed)
const suppressNextSidebarCollapse = ref(true)

const readerScrollEl = ref<HTMLElement | null>(null)
const readerOverlayEl = ref<HTMLElement | null>(null)
const articleReaderRef = ref<InstanceType<typeof ArticleReader> | null>(null)
const readerScrollProgress = ref(0)
const showScrollTop = ref(false)

let readerTouchY = 0

function onReaderTouchStart(e: TouchEvent) {
  readerTouchY = e.touches[0]!.clientY
}

function onReaderTouchMove(e: TouchEvent) {
  // Floating panels (note editor, search bar, scroll-triggered toolbar) are
  // teleported to .reader-overlay, an ancestor of .reader-scroll rather
  // than a descendant of it - since scrollEl.contains() below is false for
  // anything inside them, every touchmove there used to get preventDefault()'d
  // by the "not in the scrollable content, must be background/toolbar"
  // branch. That's meant to stop background scroll/bounce, but it also
  // blocked the note editor's own textarea from scrolling internally when
  // a note is longer than the box - preventDefault() on touchmove suppresses
  // the browser's default scroll target for that gesture entirely, not just
  // page-level scroll. Exempt them so their own native touch behavior (text
  // selection, textarea scrolling, etc.) works normally.
  const target = e.target as Node
  if (target instanceof Element && target.closest('.floating-note, .floating-search, .floating-toolbar')) {
    return
  }
  const scrollEl = readerScrollEl.value
  if (!scrollEl || !scrollEl.contains(target)) {
    e.preventDefault()
    return
  }
  const dy = e.touches[0]!.clientY - readerTouchY
  const atTop = scrollEl.scrollTop <= 0
  const atBottom = scrollEl.scrollTop + scrollEl.clientHeight >= scrollEl.scrollHeight - 1
  if ((dy > 0 && atTop) || (dy < 0 && atBottom) || (atTop && atBottom)) {
    e.preventDefault()
  }
}

function onReaderScroll() {
  const el = readerScrollEl.value
  if (!el) return
  const max = el.scrollHeight - el.clientHeight
  readerScrollProgress.value = max > 0 ? el.scrollTop / max : 0
  showScrollTop.value = el.scrollTop > 300
}

function scrollToTop() {
  readerScrollEl.value?.scrollTo({ top: 0, behavior: 'smooth' })
}

const selectedArticle = computed(() =>
  selectedId.value !== null ? articles.value.find((a) => a.id === selectedId.value) ?? null : null,
)

// Fallback author/publish-date pulled from the full article's JSON-LD, only
// ever set when the feed itself didn't provide one - see ArticleReader.vue's
// toggleFullContent(). Cleared whenever ArticleReader re-emits (article
// change, or full content toggled back off).
const fullContentMeta = ref<{ author?: string, publishedAt?: number }>({})

function onFullContentMeta(meta: { author?: string, publishedAt?: number }) {
  fullContentMeta.value = meta
}

// Some feeds (RTE Sport, at least) put their social-media page URL in the
// author field instead of a byline - not a person's name, so don't show
// it as one. Falls through to the JSON-LD fallback the same as if the
// feed's author field were empty (see ArticleReader.vue's toggleFullContent()).
function isUrlLike(value: string): boolean {
  return /^https?:\/\//i.test(value)
}

const readerAuthor = computed(() => {
  const feedAuthor = selectedArticle.value?.author ?? ''
  const usableFeedAuthor = feedAuthor && !isUrlLike(feedAuthor) ? feedAuthor : ''
  return usableFeedAuthor || fullContentMeta.value.author || ''
})
const readerDate = computed(() => fullContentMeta.value.publishedAt ?? selectedArticle.value?.updated ?? 0)

const readerLinkDomain = computed(() =>
  selectedArticle.value ? externalLinkDomain(selectedArticle.value.link, selectedArticle.value.site_url) : null,
)

function openLinkDomain() {
  const origin = originOf(selectedArticle.value?.link)
  if (origin) window.open(origin, '_blank', 'noopener,noreferrer')
}

const isFullscreen = ref(!!document.fullscreenElement)

function onFullscreenChange() {
  isFullscreen.value = !!document.fullscreenElement
}

async function toggleFullscreen() {
  if (!document.fullscreenElement) {
    await document.documentElement.requestFullscreen()
  } else {
    await document.exitFullscreen()
  }
}

onMounted(() => {
  settingsStore.load()
  settingsStore.checkSnoozeAvailable()
  settingsStore.checkSelfDestructAvailable()
  window.addEventListener('popstate', onPopState)
  document.addEventListener('fullscreenchange', onFullscreenChange)
})

onBeforeUnmount(() => {
  window.removeEventListener('popstate', onPopState)
  document.removeEventListener('fullscreenchange', onFullscreenChange)
  if (pollTimer !== null) clearInterval(pollTimer)
  document.body.style.overflow = ''
})

function findTitle(items: ApiFeedTreeItem[], id: number, isCategory: boolean): string | null {
  for (const item of items) {
    if (isCategory && item.type === 'category' && item.bare_id === id) return item.name
    if (!isCategory && item.type !== 'category' && item.bare_id === id) return item.name
    if (item.items) {
      const found = findTitle(item.items, id, isCategory)
      if (found) return found
    }
  }
  return null
}

// Drive feed selection and article loading from the current route.
let restoreArticleAttempted = false
watch(
  [() => route.name, () => route.params.id, () => route.query.viewMode, () => tree.value.length > 0],
  ([routeName, idParam, viewMode, treeReady]) => {
    if (!treeReady || (routeName !== 'feed' && routeName !== 'category')) return
    const id = parseInt(idParam as string)
    const isCategory = routeName === 'category'
    const vm = (viewMode as string) || 'all_articles'
    const title =
      id === -4 && vm === 'unread' ? 'Unread articles'
      : findTitle(tree.value, id, isCategory) ?? (isCategory ? 'Category' : 'Feed')
    feedsStore.select({ id, isCategory, title, viewMode: vm === 'all_articles' ? undefined : vm })
    const loadPromise = articlesStore.load(id, isCategory, vm)
    // Only the very first load after boot is a candidate for restoring a
    // sessionStorage-remembered open article (see restoreOpenArticle() and
    // OPEN_ARTICLE_KEY below) - every subsequent navigation is the user
    // actually browsing, not a post-reload restore, and by then
    // sessionStorage no longer has anything to restore anyway (opening or
    // closing an article always keeps it in sync).
    if (!restoreArticleAttempted) {
      restoreArticleAttempted = true
      void loadPromise.then(restoreOpenArticle)
    }
    // articlesStore.load() unconditionally resets readCountDelta (the local
    // "articles read since the last real count" compensator) on every
    // navigation, including navigating back to a view already visited this
    // session - but feedCounters/categoryCounters (the header/sidebar
    // unread counts' actual baseline) only ever get refreshed by an
    // explicit loadTree() call (mount, pull-to-refresh, mark-all-read,
    // etc.), not by ordinary navigation. Without this, going Unread -> a
    // feed's own view (e.g. via an article's source link) -> back to
    // Unread wiped the delta that was correctly discounting already-read
    // articles, while the stale pre-navigation count underneath it was
    // never updated - so the header/sidebar reverted to an inflated,
    // out-of-date number even though the article list itself reloads
    // correctly. Refreshing just the counters (not the whole tree
    // structure) on every navigation keeps both in sync cheaply.
    void feedsStore.loadFeedCounters()
  },
  { immediate: true },
)

// Lets an external link (e.g. the af_feed_advisor health report) deep-link
// straight into editing a specific feed via ?editFeed=<id> on any route.
// Rendered as its own standalone dialog (see deepLinkEditFeedId below)
// rather than routing through showFeedEditor/FeedEditor.vue - opening the
// entire Feed Management panel first just to show a dialog on top of it
// was an unnecessary, jarring detour from whatever the user was actually
// looking at (e.g. reading the health report article itself).
const deepLinkEditFeedId = ref<number | null>(null)

watch(
  () => route.query.editFeed,
  (editFeed) => {
    const id = Number(editFeed)
    if (id > 0) deepLinkEditFeedId.value = id
  },
  { immediate: true },
)

function closeDeepLinkEditFeed() {
  deepLinkEditFeedId.value = null
  if (route.query.editFeed) {
    const query = { ...route.query }
    delete query.editFeed
    router.replace({ query })
  }
}

function openManageFeedsPanel() {
  showSettings.value = false
  showFilterManager.value = false
  showFeedEditor.value = true
  settings.value.sidebar_collapsed = true
}

// Same idea as ?editFeed=<id> above, but for the general Feed Management
// panel itself (e.g. the af_feed_advisor health report's "Manage feeds"
// link) rather than one specific feed's dialog. The primary path for this
// is ArticleReader.vue's onContentClick(), which recognizes a same-page
// "?manageFeeds=1" link and emits 'manage-feeds' (see @manage-feeds above)
// straight into openManageFeedsPanel() without ever touching
// window.location.hash - deliberately, since a real hash navigation here
// would push a browser history entry on top of the reader's own
// history.pushState() (see watch(selectedId, ...) below), and cancelling
// that navigation still fires a native popstate that onPopState() can't
// tell apart from a genuine back-press, incorrectly closing the article.
//
// This route-query watcher is just the fallback for when there's no
// reader to intercept the click - e.g. the link opened directly in a
// fresh tab/window - where a real navigation to "?manageFeeds=1" is the
// only way to receive it at all, and there's no open article to lose.
watch(
  () => route.query.manageFeeds,
  (manageFeeds) => {
    if (!manageFeeds) return
    openManageFeedsPanel()
    const query = { ...route.query }
    delete query.manageFeeds
    router.replace({ query })
  },
  { immediate: true },
)

// On startup with no feed in URL, auto-navigate to All Articles with sidebar open.
let startupDone = false
watch(
  [settingsLoaded, () => tree.value.length > 0],
  ([sReady, tReady]) => {
    if (startupDone || !sReady || !tReady || route.name !== 'home') return
    startupDone = true
    settings.value.sidebar_collapsed = false
    suppressNextSidebarCollapse.value = true
    router.replace({ name: 'feed', params: { id: '-4' } })
  },
)

// Lock document scroll while an overlay panel is open so the article list
// behind it cannot scroll through touch inertia or mis-fires.
watch([showSettings, showFeedEditor, showFilterManager, showSnoozedPanel, showSelfDestructPanel, sidebarCollapsed], ([s, f, fm, sn, sd, collapsed]) => {
  // The sidebar only becomes a full-screen takeover (hiding .main-content
  // entirely - see the max-width: 600px block further down) below that same
  // breakpoint. Above it, the sidebar sits beside a fully visible,
  // interactive main-content - locking body scroll just because the
  // sidebar happens to be expanded made the article list unscrollable
  // there for no reason.
  const sidebarIsFullScreenOverlay = !collapsed && window.matchMedia('(max-width: 600px)').matches
  document.body.style.overflow = (s || f || fm || sn || sd || sidebarIsFullScreenOverlay) ? 'hidden' : ''
})

// On mobile (<=600px), opening the sidebar hides .main-content entirely via
// display: none (see the max-width: 600px block below), which collapses the
// window's scrollable height while it's hidden - so scrollY reads 0 there
// regardless of where the list actually was. A previous version of this fix
// captured and restored scrollY symmetrically on every toggle, but that
// broke in practice: the "restore" that runs right after *opening* fires
// while main-content is already hidden, so window.scrollTo() has nothing to
// scroll and just clamps to 0 - stamping the true position over with 0
// before the *closing* toggle ever gets a chance to read it, so the list
// always ended up back at the top. Only capture scrollY on the transition
// where content is still visible (closed -> open) and only restore it on
// the reverse transition (open -> closed, after nextTick's DOM patch has
// made main-content visible again), so the saved value is never read back
// through the intervening hidden state. Gated to the mobile breakpoint since
// main-content is never actually hidden above it, where restoring an older
// scrollY would fight any scrolling the user did while the sidebar was open.
let scrollYBeforeSidebarOpen = 0
watch(sidebarCollapsed, (collapsed) => {
  if (!window.matchMedia('(max-width: 600px)').matches) return
  if (!collapsed) {
    scrollYBeforeSidebarOpen = window.scrollY
  } else {
    const y = scrollYBeforeSidebarOpen
    nextTick(() => window.scrollTo(0, y))
  }
})

// Above the mobile breakpoint, opening or closing the sidebar animates
// .main-content's margin-left, so the article cards re-wrap to a new width
// and grow or shrink in height while scrollY stays put - the list appears to
// jump by however much the cards above the viewport changed height. Keep
// the top-most visible card at the same distance from the top of the window
// instead, correcting every frame until the transition ends. Runs before
// the DOM update (watch's default 'pre' flush) so the card and its position
// are read at the old width.
const TOPBAR_SELECTOR = '.topbar'
let sidebarAnchorFrame = 0
watch(sidebarCollapsed, () => {
  if (window.matchMedia('(max-width: 600px)').matches) return
  cancelAnimationFrame(sidebarAnchorFrame)
  const topbarBottom = document.querySelector(TOPBAR_SELECTOR)?.getBoundingClientRect().bottom ?? 0
  const cards = document.querySelectorAll<HTMLElement>('.main-content [data-id]')
  const anchor = Array.from(cards).find((el) => el.getBoundingClientRect().bottom > topbarBottom)
  if (!anchor || window.scrollY === 0) return
  const offset = anchor.getBoundingClientRect().top
  const main = document.querySelector<HTMLElement>('.main-content')
  const duration = main ? parseFloat(getComputedStyle(main).transitionDuration) * 1000 || 0 : 0
  const until = performance.now() + duration + 100
  const keep = () => {
    if (!anchor.isConnected) return
    const drift = anchor.getBoundingClientRect().top - offset
    if (Math.abs(drift) >= 1) window.scrollBy(0, drift)
    if (performance.now() < until) sidebarAnchorFrame = requestAnimationFrame(keep)
  }
  sidebarAnchorFrame = requestAnimationFrame(keep)
})

// Clear the tag-derived prefill once the filter manager closes, so reopening
// it normally (e.g. via the sidebar button) starts at the blank list again.
watch(showFilterManager, (open) => {
  if (!open) filterManagerInitialFilter.value = null
})

// Pressing back while the feed management panel is open should close just
// that panel, not navigate away from Rhesus entirely (there was nothing
// pushed for it before, so the browser's back button fell through to
// whatever real history entry preceded this page). Pushes its own entry on
// open, mirroring the article overlay below, so there's always something
// for the back button to consume.
//
// Opening it from the sidebar pushes that entry while the sidebar is still
// open (on mobile it hides the list entirely), so the browser records the
// list's scroll position from before the sidebar closed and restores that
// on the way back. Track the list's settled position while the panel is
// open instead, and put it back after the pop. Chrome applies its own
// restore after popstate, so ours waits two frames to land after it; that
// restore also happens after popstate has stopped the tracking below.
let scrollYBeforeFeedEditor: number | null = null
let skipFeedEditorScrollRestore = false
function trackFeedEditorScroll() {
  if (showFeedEditor.value) scrollYBeforeFeedEditor = window.scrollY
}
window.addEventListener('scroll', trackFeedEditorScroll, { passive: true })
onBeforeUnmount(() => window.removeEventListener('scroll', trackFeedEditorScroll))
watch(showFeedEditor, (isOpen, wasOpen) => {
  if (isOpen && !wasOpen) {
    history.pushState({ feedEditorOverlay: true }, '')
    feedEditorHistoryPushed.value = true
    nextTick(trackFeedEditorScroll)
  }
})

function restoreScrollAfterFeedEditor() {
  const y = scrollYBeforeFeedEditor
  scrollYBeforeFeedEditor = null
  if (skipFeedEditorScrollRestore) { skipFeedEditorScrollRestore = false; return }
  if (y === null) return
  requestAnimationFrame(() => requestAnimationFrame(() => window.scrollTo(0, y)))
}

function closeFeedEditor() {
  if (feedEditorHistoryPushed.value) {
    feedEditorHistoryPushed.value = false
    history.back()
  } else {
    showFeedEditor.value = false
  }
}

// Periodic polling: restart the timer whenever the interval setting changes.
let pollTimer: ReturnType<typeof setInterval> | null = null
watch(
  () => settings.value.poll_interval,
  (minutes) => {
    if (pollTimer !== null) {
      clearInterval(pollTimer)
      pollTimer = null
    }
    if (minutes > 0) pollTimer = setInterval(refresh, minutes * 60 * 1000)
  },
)

watch(selection, (newSel) => {
  showArticleSearch.value = false
  if (suppressNextSidebarCollapse.value) {
    suppressNextSidebarCollapse.value = false
    return
  }
  if (newSel && !settings.value.sidebar_collapsed) settings.value.sidebar_collapsed = true
})

// Persists which article is open across a full reload - notably Android
// killing Firefox's backgrounded tab and recreating it on return from
// another app, which loses all in-memory state (the reader overlay
// included) and just re-boots Rhesus fresh from the current URL. The URL
// itself deliberately never encodes the open article (see the
// history.pushState() call below), only the selected feed/list - the route
// watcher already re-derives that correctly on its own after a reload, so
// this only needs to cover the one gap it doesn't: which article, if any,
// was open on top of it. See restoreOpenArticle() below for the other half.
const OPEN_ARTICLE_KEY = 'ttrss-open-article-id'

// The other half of the restore: called once, after the first article list
// this boot has finished loading (see the route watcher above). Opening the
// remembered article before the reload very likely already marked it read
// (see select() in stores/articles.ts) - which drops it right back out of a
// currently unread-filtered reload of the same view, so this goes through
// selectRestored() rather than select() to fetch it directly by id when
// that happens, instead of assuming it's already in the freshly loaded
// list. Drops the stale sessionStorage entry on any failure (deleted
// article, expired session, etc.) rather than retrying it forever.
async function restoreOpenArticle() {
  const raw = sessionStorage.getItem(OPEN_ARTICLE_KEY)
  if (!raw) return
  const id = Number(raw)
  if (!Number.isFinite(id) || !(await articlesStore.selectRestored(id))) {
    sessionStorage.removeItem(OPEN_ARTICLE_KEY)
  }
}

watch(selectedId, (newId, oldId) => {
  if (newId !== null) {
    sessionStorage.setItem(OPEN_ARTICLE_KEY, String(newId))
  } else {
    sessionStorage.removeItem(OPEN_ARTICLE_KEY)
  }
  if (newId !== null && oldId === null) {
    history.pushState({ articleOverlay: true }, '')
    historyPushed.value = true
    window.scrollTo({ top: window.scrollY, behavior: 'instant' })
    nextTick().then(() => {
      const el = readerOverlayEl.value
      if (!el) return
      el.addEventListener('touchstart', onReaderTouchStart, { passive: true })
      el.addEventListener('touchmove', onReaderTouchMove, { passive: false })
    })
  }
})

function onPopState() {
  // The feed management panel pushed its own entry when it opened (see the
  // showFeedEditor watcher above) - consume it here rather than falling
  // through to the article-closing logic below, whether or not an article
  // happens to be open underneath it.
  if (showFeedEditor.value) {
    feedEditorHistoryPushed.value = false
    showFeedEditor.value = false
    restoreScrollAfterFeedEditor()
    return
  }
  // The label popup consumes a back-press to close itself rather than
  // exiting the article - re-push the article's own history entry so the
  // pop we just absorbed doesn't leave the article one back-press short.
  if (articleReaderRef.value?.isLabelMenuOpen) {
    articleReaderRef.value.closeLabelMenuForBackButton()
    history.pushState({ articleOverlay: true }, '')
    return
  }
  // Same idea as the label popup above, for the Edit feed / Add new feed
  // dialogs opened from the article's own more menu.
  if (articleReaderRef.value?.isFeedEditDialogOpen) {
    articleReaderRef.value.closeFeedEditDialogForBackButton()
    history.pushState({ articleOverlay: true }, '')
    return
  }
  if (articleReaderRef.value?.isAddFeedDialogOpen) {
    articleReaderRef.value.closeAddFeedDialogForBackButton()
    history.pushState({ articleOverlay: true }, '')
    return
  }
  if (articleReaderRef.value?.isInfoPopupOpen) {
    articleReaderRef.value.closeInfoPopupForBackButton()
    history.pushState({ articleOverlay: true }, '')
    return
  }
  // The lightbox pushes its own history entry and handles this same popstate
  // itself (see ArticleReader.vue's onLightboxPopstate) - if it's still open
  // here, this pop is just closing the lightbox, not the article.
  if (articleReaderRef.value?.isLightboxOpen) return
  showScrollTop.value = false
  historyPushed.value = false
  articlesStore.select(null)
}

function focusOverlay(vnode: VNode) {
  (vnode.el as HTMLElement).focus()
}

function closeReader() {
  showScrollTop.value = false
  // Closing via the close button or Escape (rather than the back button)
  // should always close the article outright, even if the label popup
  // happens to be open - reset it first so onPopState doesn't mistake the
  // history.back() below for a back-press that should only close the popup.
  articleReaderRef.value?.closeLabelMenuForBackButton()
  if (historyPushed.value) {
    historyPushed.value = false
    history.back()
  } else {
    articlesStore.select(null)
  }
}

function goToFeed(feedId: number) {
  historyPushed.value = false
  articlesStore.select(null)
  router.replace({ name: 'feed', params: { id: String(feedId) } })
}

// Browsers don't expose which search engine the user has set as default -
// that's a browser-internal setting with no web API, for the same privacy
// reasons a page can't read other browser settings - so this links to
// whichever engine is chosen in Settings, rather than "the" default.
const SEARCH_ENGINE_URLS: Record<UiSettings['search_engine'], string> = {
  duckduckgo: 'https://duckduckgo.com/?q=',
  google: 'https://www.google.com/search?q=',
  bing: 'https://www.bing.com/search?q=',
}

// Matches the marker af_enhance_content appends to author names sourced
// from twitter:creator/twitter:site rather than a real og:article:author
// byline (see TWITTER_AUTHOR_ICON in that plugin's init.php) - a handle
// like "@ripelabs" is often the publication's own account, not the
// individual writer, so search for "twitter" instead of the feed title.
const TWITTER_AUTHOR_MARKER = ' 🐦'

function searchAuthor(name: string, feedTitle?: string) {
  const isTwitterAuthor = name.endsWith(TWITTER_AUTHOR_MARKER)
  const cleanName = isTwitterAuthor ? name.slice(0, -TWITTER_AUTHOR_MARKER.length) : name
  const secondTerm = isTwitterAuthor ? 'twitter' : feedTitle
  const query = secondTerm ? `${cleanName} ${secondTerm}` : cleanName
  const base = SEARCH_ENGINE_URLS[settingsStore.settings.search_engine]
  window.open(`${base}${encodeURIComponent(query)}`, '_blank', 'noopener,noreferrer')
}

function selectionSiteUrl(): string | undefined {
  const sel = feedsStore.selection
  if (!sel || sel.isCategory || sel.id <= 0) return undefined
  return articles.value.find((a) => a.feed_id === sel.id)?.site_url
}

const canOpenFeedUrl = computed(() => !!selectionSiteUrl())

function openFeedUrl() {
  const url = selectionSiteUrl()
  if (url) window.open(url, '_blank', 'noopener,noreferrer')
}

// The toolbar button cycles through the same three values the Theme select in
// SettingsPanel offers, so the two controls cannot disagree. The icon shows the
// theme that is currently *set* rather than the one a click would move to -
// with three states 'system' is otherwise indistinguishable from whichever of
// light/dark it happens to resolve to right now.
const THEME_CYCLE = ['light', 'dark', 'system'] as const

const THEME_NEXT_LABEL: Record<UiSettings['theme'], string> = {
  light: 'Theme: light. Switch to dark',
  dark: 'Theme: dark. Switch to system',
  system: 'Theme: system. Switch to light',
}

const themeLabel = computed(() => THEME_NEXT_LABEL[settings.value.theme])

function toggleSidebar() {
  settings.value.sidebar_collapsed = !settings.value.sidebar_collapsed
}

function toggleTheme() {
  const i = THEME_CYCLE.indexOf(settings.value.theme as (typeof THEME_CYCLE)[number])
  settings.value.theme = THEME_CYCLE[(i + 1) % THEME_CYCLE.length]!
}

async function markAll() {
  confirmMarkAll.value = false
  const sel = feedsStore.selection
  if (sel) await articlesStore.markAllRead()
}

async function logout() {
  confirmLogout.value = false
  await authStore.logout()
  router.push('/login')
}

function toggleSettings() {
  closeFeedEditor()
  showSettings.value = !showSettings.value
}

// Close the panel, then show the feed. Closing goes back past the history
// entry the panel pushed, so the route change waits for that popstate;
// otherwise the back-step would land on the route we were on before.
function openFeedFromEditor(feedId: number) {
  if (!feedEditorHistoryPushed.value) {
    showFeedEditor.value = false
    goToFeed(feedId)
    return
  }
  // A different feed's list starts at the top, not where this one was.
  skipFeedEditorScrollRestore = true
  window.addEventListener('popstate', () => setTimeout(() => goToFeed(feedId)), { once: true })
  closeFeedEditor()
}

function toggleFeedEditor() {
  if (showFeedEditor.value) {
    closeFeedEditor()
    return
  }
  showSettings.value = false
  showFilterManager.value = false
  showFeedEditor.value = true
  settings.value.sidebar_collapsed = true
}

function toggleFilterManager() {
  showSettings.value = false
  closeFeedEditor()
  showFilterManager.value = !showFilterManager.value
  if (showFilterManager.value) settings.value.sidebar_collapsed = true
}

function openMoreMenu(event: MouseEvent) {
  if (showMoreMenu.value) { showMoreMenu.value = false; return }
  const btn = event.currentTarget as HTMLElement
  moreMenuStyle.value = anchorPopupStyle(btn.getBoundingClientRect(), 200)
  showMoreMenu.value = true
}

function onCreateFilterFromTags(tags: string[]) {
  filterManagerInitialFilter.value = {
    title: tags.join(', '),
    rules: tags.map(tag => ({ ...blankRule(), filter_type: 7, reg_exp: `^${escapeRegExp(tag)}$` })),
  }
  showSettings.value = false
  closeFeedEditor()
  showFilterManager.value = true
  settings.value.sidebar_collapsed = true
}

let longPressTimer: ReturnType<typeof setTimeout> | null = null
let titleLongPressExecuted = false
let pendingCopyEl: HTMLTextAreaElement | null = null
let pendingCopyLabel = ''
let titlePointerStartX = 0
let titlePointerStartY = 0

function buildCopyText(): { text: string; label: string } {
  const article = selectedArticle.value
  if (!article) return { text: '', label: '' }
  const action = settings.value.long_press_title
  if (action === 'copy_text') {
    const div = document.createElement('div')
    div.innerHTML = article.content ?? ''
    return { text: div.textContent ?? '', label: 'Text copied' }
  }
  if (action === 'copy_link') return { text: article.link ?? '', label: 'Link copied' }
  if (action === 'copy_markdown') return { text: `[${article.title}](${article.link})`, label: 'Markdown link copied' }
  return { text: '', label: '' }
}

function onTitlePointerDown(e: PointerEvent) {
  titleLongPressExecuted = false
  pendingCopyEl = null
  pendingCopyLabel = ''
  titlePointerStartX = e.clientX
  titlePointerStartY = e.clientY
  if (settings.value.long_press_title === 'none') return

  // Build the copy text and pre-focus a textarea now, while we're inside a
  // user-gesture handler. execCommand('copy') requires either a synchronous
  // user gesture or a pre-existing selection — holding focus on a textarea
  // during the 600 ms timer gives us that without changing the fire-at-600ms UX.
  const { text, label } = buildCopyText()
  if (text) {
    const el = document.createElement('textarea')
    el.value = text
    el.setAttribute('readonly', '')
    el.style.cssText = 'position:absolute;left:-9999px;top:0;width:1px;height:1px;'
    document.body.appendChild(el)
    el.focus()
    el.select()
    pendingCopyEl = el
    pendingCopyLabel = label
  }

  longPressTimer = setTimeout(() => {
    longPressTimer = null
    executeTitleLongPress()
  }, 600)
  ;(e.currentTarget as HTMLElement).setPointerCapture(e.pointerId)
}

function cleanupPendingCopy() {
  if (pendingCopyEl) {
    document.body.removeChild(pendingCopyEl)
    pendingCopyEl = null
  }
}

function onTitlePointerUp() {
  if (longPressTimer !== null) {
    clearTimeout(longPressTimer)
    longPressTimer = null
    cleanupPendingCopy()
  }
}

function onTitlePointerCancel() {
  if (longPressTimer !== null) {
    clearTimeout(longPressTimer)
    longPressTimer = null
  }
  cleanupPendingCopy()
}

function onTitlePointerMove(e: PointerEvent) {
  if (longPressTimer === null) return
  const dx = e.clientX - titlePointerStartX
  const dy = e.clientY - titlePointerStartY
  if (Math.sqrt(dx * dx + dy * dy) > 10) onTitlePointerCancel()
}

function openTitleLink() {
  if (titleLongPressExecuted) {
    titleLongPressExecuted = false
    return
  }
  const link = selectedArticle.value?.link
  if (link) window.open(link, '_blank', 'noopener,noreferrer')
}

function executeTitleLongPress() {
  titleLongPressExecuted = true
  const el = pendingCopyEl
  const label = pendingCopyLabel
  pendingCopyEl = null
  pendingCopyLabel = ''

  if (el) {
    el.select()
    const ok = document.execCommand('copy')
    document.body.removeChild(el)
    if (ok) {
      navigator.vibrate?.(50)
      if (!browserShowsNativeToast) showCopyToast(label)
      return
    }
  }

  const { text } = buildCopyText()
  if (!text) return
  void navigator.clipboard?.writeText(text).then(() => {
    navigator.vibrate?.(50)
    if (!browserShowsNativeToast) showCopyToast(label)
  })
}

function showCopyToast(label: string) {
  copyToast.value = label
  setTimeout(() => { copyToast.value = null }, 2000)
}


function onIconBtnPointerDown(e: PointerEvent) {
  const btn = e.currentTarget as HTMLElement
  btn.classList.add('pressed')
  const cleanup = () => {
    btn.classList.remove('pressed')
    btn.removeEventListener('pointerup', cleanup)
    btn.removeEventListener('pointercancel', cleanup)
    btn.removeEventListener('pointerleave', cleanup)
  }
  btn.addEventListener('pointerup', cleanup)
  btn.addEventListener('pointercancel', cleanup)
  btn.addEventListener('pointerleave', cleanup)
}

async function refresh() {
  const sel = feedsStore.selection
  if (sel) await articlesStore.load(sel.id, sel.isCategory, sel.viewMode)
  await feedsStore.loadTree()
}
</script>

<style scoped>
.app-shell {
  min-height: 100dvh;
}

.topbar {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  height: var(--topbar-height);
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 0 16px;
  background: var(--color-surface);
  border-bottom: 1px solid var(--color-border);
  z-index: 10;
}

.topbar-title {
  flex: 1;
  font-size: var(--font-size-lg);
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.topbar-title-link {
  cursor: pointer;
}

.topbar-title-link:hover {
  text-decoration: underline;
}

.topbar-unread {
  font-size: var(--font-size-sm);
  font-weight: 400;
  margin-left: 4px;
}

.topbar-actions {
  display: flex;
  align-items: center;
  gap: 4px;
}

.icon-btn {
  width: 32px;
  height: 32px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 4px;
  font-size: 16px;
  color: var(--color-text-secondary);
  transition: background var(--transition-fast), color var(--transition-fast);
  text-decoration: none;
}

.icon-btn.pressed {
  background: var(--color-surface-raised);
  color: var(--color-text-primary);
}

.more-menu-backdrop {
  position: fixed;
  inset: 0;
  z-index: 199;
}

.more-menu-popup {
  position: fixed;
  background: var(--color-surface-raised);
  border: 1px solid var(--color-border);
  border-radius: 8px;
  z-index: 200;
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.3);
  overflow: hidden;
}

.more-menu-option {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  padding: 12px 16px;
  text-align: left;
  font-size: var(--font-size-sm);
  color: var(--color-text-primary);
  transition: background var(--transition-fast);
  white-space: nowrap;
}

.more-menu-option:hover {
  background: var(--color-surface);
}

.sidebar {
  position: fixed;
  top: var(--topbar-height);
  left: 0;
  bottom: 0;
  width: var(--sidebar-width);
  background: var(--color-surface);
  border-right: 1px solid var(--color-border);
  overflow: hidden;
  display: flex;
  flex-direction: column;
  transition: transform var(--transition-normal);
  z-index: 9;
}

.sidebar-collapsed .sidebar {
  transform: translateX(-100%);
}

.sidebar-brand {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding: 14px 16px;
  border-bottom: 1px solid var(--color-border);
  color: var(--color-text-primary);
  text-align: left;
  flex-shrink: 0;
  white-space: nowrap;
  transition: background var(--transition-fast);
}

.sidebar-brand:hover {
  background: var(--color-surface-raised);
}

.brand-icon {
  width: 24px;
  height: 24px;
  border-radius: 4px;
  flex-shrink: 0;
}

.brand-text {
  display: flex;
  flex-direction: column;
  gap: 1px;
  min-width: 0;
}

.brand-name {
  font-size: var(--font-size-lg);
  font-weight: 700;
  letter-spacing: -0.02em;
  line-height: 1.2;
}

.brand-meta {
  font-size: var(--font-size-xs, 11px);
  font-weight: 400;
  color: var(--color-text-muted);
  letter-spacing: 0;
  white-space: nowrap;
}

.sidebar-manage {
  flex-shrink: 0;
  border-top: 1px solid var(--color-border);
}

.sidebar-footer {
  flex-shrink: 0;
  border-top: 1px solid var(--color-border);
}

.sidebar-footer-btn {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  padding: 10px 16px;
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
  text-align: left;
  white-space: nowrap;
  transition: background var(--transition-fast), color var(--transition-fast);
}

.sidebar-footer-btn:hover {
  background: var(--color-surface-raised);
  color: var(--color-text-primary);
}

.sidebar-footer-btn.active {
  color: var(--color-accent);
}

.sidebar-footer-btn--signout {
  color: var(--color-danger);
}

.sidebar-footer-btn--signout:hover {
  color: var(--color-danger);
  background: color-mix(in srgb, var(--color-danger) 10%, transparent);
}

.main-content {
  margin-top: var(--topbar-height);
  margin-left: var(--sidebar-width);
  transition: margin-left var(--transition-normal);
  position: relative;
}

.sidebar-collapsed .main-content {
  margin-left: 0;
}

.content-overlay {
  position: fixed;
  top: var(--topbar-height);
  left: var(--sidebar-width);
  right: 0;
  bottom: 0;
  z-index: 10;
  background: var(--color-surface);
  overflow-y: auto;
  overscroll-behavior: contain;
  transition: left var(--transition-normal);
}

.sidebar-collapsed .content-overlay {
  left: 0;
}

.settings-overlay {
  position: fixed;
  top: var(--topbar-height);
  left: var(--sidebar-width);
  right: 0;
  bottom: 0;
  /* One above .reader-overlay's z-index: normally these two never coexist
     (the topbar buttons that open Settings/Feed Management/etc. sit at
     z-index 10, beneath the full-height reader-overlay, so they're
     unreachable while reading), except when the health report's "Manage
     feeds" link opens this panel directly while keeping the article open
     (see openManageFeedsPanel() in the script below) - it needs to win
     that stacking, not be hidden behind the still-open reader. */
  z-index: 21;
  background: var(--color-bg);
  overflow: hidden;
  outline: none;
  transition: left var(--transition-normal);
}

.sidebar-collapsed .settings-overlay {
  left: 0;
}

/* When this panel is stacked on top of an open article (see
   openManageFeedsPanel() and the "over-reader" class binding above), the
   .reader-overlay behind it already covers the full viewport including
   the topbar/sidebar - top: var(--topbar-height) here would otherwise
   leave a gap at the top showing the reader poking through underneath,
   since there's no normal topbar in that state to fill it. */
.settings-overlay--over-reader {
  top: 0;
  left: 0;
}

.settings-close {
  position: absolute;
  top: 12px;
  right: 12px;
  width: 32px;
  height: 32px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 4px;
  font-size: 14px;
  color: var(--color-text-secondary);
  z-index: 1;
  transition: background var(--transition-fast), color var(--transition-fast);
}

.settings-close:hover {
  background: var(--color-surface-raised);
  color: var(--color-text-primary);
}

.reader-overlay {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  height: 100dvh;
  z-index: 20;
  display: flex;
}

.reader-overlay-backdrop {
  position: absolute;
  inset: 0;
  background: rgba(0, 0, 0, 0.4);
}

.reader-overlay-panel {
  position: relative;
  width: 100%;
  height: 100%;
  background: #1e1c1a;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.reader-progress-bar {
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  height: 3px;
  background: var(--color-accent);
  transform-origin: left;
  z-index: 2;
  pointer-events: none;
}

.reader-close {
  position: absolute;
  top: 12px;
  right: 12px;
  width: 32px;
  height: 32px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 4px;
  font-size: 14px;
  color: var(--color-text-secondary);
  z-index: 1;
  transition: background var(--transition-fast), color var(--transition-fast);
}

.reader-close:hover {
  background: var(--color-surface-raised);
  color: var(--color-text-primary);
}

.reader-scroll {
  --reader-h-pad: clamp(24px, 8vw, 80px);
  overflow-y: auto;
  /* Reserve the scrollbar's space even when the content doesn't yet overflow.
     Without this, the loading state ("Loading article...") is short enough to
     need no scrollbar, so the content box is full width - then the fetched
     article overflows, the scrollbar appears, and the box narrows. Everything
     sized off that width visibly jumps: the hero image (width: 100%) shrinks
     and .reader-toolbar's space-between icons close up. Reserving the gutter
     keeps the width constant across the load, and avoids the full relayout
     that width change would otherwise force. */
  scrollbar-gutter: stable;
  height: 100%;
  padding: 24px var(--reader-h-pad);
  overscroll-behavior: contain;
}

.reader-title {
  font-size: 2em;
  font-weight: 700;
  line-height: var(--line-height-tight);
  margin-bottom: 10px;
  padding-right: 40px;
  user-select: none;
  cursor: pointer;
}

.reader-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 0;
  margin-bottom: 20px;
  font-size: var(--font-size-sm);
  color: var(--color-text-muted);
}

.reader-meta-feed {
  cursor: pointer;
}

.reader-meta-feed:hover {
  color: var(--color-text-primary);
  text-decoration: underline;
}

.reader-meta-domain {
  cursor: pointer;
}

.reader-meta-domain:hover {
  color: var(--color-text-primary);
  text-decoration: underline;
}

.reader-meta-author {
  cursor: pointer;
}

.reader-meta-author:hover {
  color: var(--color-text-primary);
  text-decoration: underline;
}

.reader-meta span + span::before {
  content: ' \B7 ';
  padding: 0 4px;
}


.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s;
}

.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}

.copy-toast {
  position: fixed;
  bottom: 24px;
  left: 50%;
  transform: translateX(-50%);
  background: var(--color-text-primary);
  color: var(--color-bg);
  font-size: var(--font-size-sm);
  padding: 8px 16px;
  border-radius: 20px;
  z-index: 100;
  pointer-events: none;
  white-space: nowrap;
}

.toast-enter-active,
.toast-leave-active {
  transition: opacity 0.2s, transform 0.2s;
}

.toast-enter-from,
.toast-leave-to {
  opacity: 0;
  transform: translateX(-50%) translateY(8px);
}

.overlay-enter-active,
.overlay-leave-active {
  transition: opacity var(--transition-normal);
}

.overlay-enter-active .reader-overlay-panel,
.overlay-leave-active .reader-overlay-panel {
  transition: transform var(--transition-normal);
}

.overlay-enter-from,
.overlay-leave-to {
  opacity: 0;
}

.overlay-enter-from .reader-overlay-panel,
.overlay-leave-to .reader-overlay-panel {
  transform: translateX(100%);
}

@media (max-width: 600px) {
  .sidebar {
    width: 100%;
  }

  .main-content {
    margin-left: 0;
  }

  .content-overlay {
    left: 0;
  }

  .settings-overlay {
    left: 0;
  }

  .app-shell:not(.sidebar-collapsed) .topbar-title,
  .app-shell:not(.sidebar-collapsed) .topbar-actions,
  .app-shell:not(.sidebar-collapsed) .main-content {
    display: none;
  }
}
</style>

<style>
[data-theme='light'] .reader-overlay-panel {
  background: var(--color-surface);
}

html[data-input='mouse'] .icon-btn:hover {
  background: var(--color-surface-raised);
  color: var(--color-text-primary);
}
</style>
