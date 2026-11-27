<template>
  <nav class="feed-tree">
    <template v-for="item in organizedTree" :key="item.id">
      <template v-if="item.type === 'divider'">
        <div class="section-divider" />
      </template>
      <template v-else-if="item.type === 'cat-group'">
        <button
          class="category-row"
          :class="{ open: openCats.has(item.bare_id) }"
          @click="toggleCat(item.bare_id)"
        >
          <span class="chevron">
            <ChevronDown v-if="openCats.has(item.bare_id)" :size="12" />
            <ChevronRight v-else :size="12" />
          </span>
          <span class="cat-title">{{ item.name }}</span>
          <span v-if="item.unread > 0" class="feed-unread">{{ item.unread }}</span>
        </button>
        <div v-if="openCats.has(item.bare_id)" class="category-feeds">
          <template v-for="cat in item.items" :key="cat.id">
            <button
              class="category-row subcategory-row"
              :class="{ open: openCats.has(cat.bare_id) }"
              @click="toggleCat(cat.bare_id)"
            >
              <span class="chevron">
                <ChevronDown v-if="openCats.has(cat.bare_id)" :size="12" />
                <ChevronRight v-else :size="12" />
              </span>
              <span class="cat-title">{{ cat.name }}</span>
              <span v-if="cat.unread > 0" class="feed-unread">{{ cat.unread }}</span>
            </button>
            <div v-if="openCats.has(cat.bare_id)" class="category-feeds subcategory-feeds">
              <FeedItem
                v-for="feed in cat.items ?? []"
                :key="feed.id"
                :item="feed"
                :selected="isFeedSelected(feed)"
                @select="selectFeed(feed)"
              />
            </div>
          </template>
        </div>
      </template>
      <template v-else-if="item.type === 'category'">
        <button
          class="category-row"
          :class="{ open: openCats.has(item.bare_id) }"
          @click="toggleCat(item.bare_id)"
        >
          <span class="chevron">
            <ChevronDown v-if="openCats.has(item.bare_id)" :size="12" />
            <ChevronRight v-else :size="12" />
          </span>
          <span class="cat-title">{{ item.name }}</span>
          <span v-if="item.unread > 0" class="feed-unread">{{ item.unread }}</span>
        </button>
        <div v-if="openCats.has(item.bare_id) && item.bare_id === -1" class="category-feeds">
          <FeedItem
            v-for="feed in splitLists(item.items ?? []).main"
            :key="feed.id"
            :item="feed"
            :selected="isFeedSelected(feed)"
            :always-show-count="feed.bare_id === -4 && feed.viewMode === 'unread'"
            @select="selectFeed(feed)"
          />
          <template v-if="splitLists(item.items ?? []).more.length">
            <button class="more-row" :aria-expanded="listsMoreOpen" @click="listsMoreOpen = !listsMoreOpen">
              <span class="chevron">
                <ChevronDown v-if="listsMoreOpen" :size="12" />
                <ChevronRight v-else :size="12" />
              </span>
              <span class="cat-title">More</span>
            </button>
            <div v-if="listsMoreOpen" class="more-feeds">
              <FeedItem
                v-for="feed in splitLists(item.items ?? []).more"
                :key="feed.id"
                :item="feed"
                :selected="isFeedSelected(feed)"
                @select="selectFeed(feed)"
              />
            </div>
          </template>
        </div>
        <div v-else-if="openCats.has(item.bare_id)" class="category-feeds">
          <FeedItem
            v-for="feed in item.items ?? []"
            :key="feed.id"
            :item="feed"
            :selected="isFeedSelected(feed)"
            :deletable="item.bare_id === -2"
            @select="selectFeed(feed)"
            @long-press="labelToDelete = feed"
          />
        </div>
      </template>
      <template v-else>
        <FeedItem
          :item="item"
          :selected="isFeedSelected(item)"
          :always-show-count="'bare_id' in item && item.bare_id === -4 && item.viewMode === 'unread'"
          @select="selectFeed(item)"
        />
      </template>
    </template>
  </nav>

  <ConfirmDialog
    v-if="labelToDelete"
    :message="`Delete label '${labelToDelete.name}'? This cannot be undone.`"
    @confirm="confirmDeleteLabel"
    @cancel="labelToDelete = null"
  />
</template>

<script setup lang="ts">
import { ref, computed, onMounted, watch } from 'vue'
import { storeToRefs } from 'pinia'
import { useRouter, useRoute } from 'vue-router'
import { useFeedsStore } from '@/stores/feeds'
import { useArticlesStore } from '@/stores/articles'
import { ChevronDown, ChevronRight } from 'lucide-vue-next'
import FeedItem from './FeedItem.vue'
import ConfirmDialog from '@/components/ConfirmDialog.vue'
import { deleteLabel } from '@/api/articles'
import type { ApiFeedTreeItem } from '@/types/api'

type SentinelItem =
  | { type: 'divider'; id: string; bare_id: number }
  | { type: 'cat-group'; id: string; name: string; bare_id: number; unread: number; items: ApiFeedTreeItem[] }
type TreeRow = ApiFeedTreeItem | SentinelItem

const emit = defineEmits<{ navigate: [] }>()
const router = useRouter()
const route = useRoute()
const feedsStore = useFeedsStore()
const articlesStore = useArticlesStore()
const { tree, starredCount, labelCounts, allArticlesCount, feedCounters, categoryCounters } = storeToRefs(feedsStore)

const openCats = ref<Set<number>>(new Set())
const labelToDelete = ref<ApiFeedTreeItem | null>(null)

// TT-RSS label feed_id = LABEL_BASE_INDEX - 1 - label_db_id = -1025 - label_db_id
// (classes/Labels.php::label_to_feed_id), so label_db_id = -(bare_id + 1025).
function labelDbId(bareId: number): number {
  return -(bareId + 1025)
}

async function confirmDeleteLabel() {
  if (!labelToDelete.value) return
  await deleteLabel(labelDbId(labelToDelete.value.bare_id))
  labelToDelete.value = null
  await feedsStore.loadTree()
}

function insertAfter(
  items: ApiFeedTreeItem[],
  afterId: number,
  newItem: ApiFeedTreeItem,
): ApiFeedTreeItem[] {
  const result: ApiFeedTreeItem[] = []
  for (const item of items) {
    if (item.type === 'category' && item.items) {
      result.push({ ...item, items: insertAfter(item.items, afterId, newItem) })
    } else {
      result.push(item)
      if (item.bare_id === afterId) result.push(newItem)
    }
  }
  return result
}

function findInTree(items: ApiFeedTreeItem[], bareId: number): ApiFeedTreeItem | undefined {
  for (const item of items) {
    if (item.type === 'feed' && item.bare_id === bareId) return item
    if (item.type === 'category' && item.items) {
      const found = findInTree(item.items, bareId)
      if (found) return found
    }
  }
  return undefined
}

// getFeedTree's own "unread" field is a real number only for the hardcoded
// virtual feeds under "Special"/"Labels" - for every ordinary subscribed
// feed or user category it's a bogus -1 sentinel (confirmed directly
// against a live server response), which silently suppressed the sidebar's
// unread badge for every regular feed (indistinguishable from a genuine
// zero, since both hide the badge). feedCounters/categoryCounters (from
// the dedicated getCounters() call TT-RSS's own web client relies on for
// exactly this) carry the real numbers. Only overwrites entries that
// actually need it - the already-correct virtual/label rows are left
// alone, avoiding any behavioral change from timing skew between the two
// separate API calls.
function withRealUnreadCounts(
  items: ApiFeedTreeItem[],
  feedCounters: Record<number, number>,
  categoryCounters: Record<number, number>,
): ApiFeedTreeItem[] {
  return items.map((item) => {
    if (item.type === 'category') {
      const real = item.unread < 0 ? categoryCounters[item.bare_id] : undefined
      return {
        ...item,
        ...(real !== undefined ? { unread: real } : {}),
        items: item.items ? withRealUnreadCounts(item.items, feedCounters, categoryCounters) : item.items,
      }
    }
    if (item.type === 'feed' && item.unread < 0) {
      const real = feedCounters[item.bare_id]
      if (real !== undefined) return { ...item, unread: real }
    }
    return item
  })
}

// Replaces the Starred (bare_id -1) feed item's unread count with the total
// starred count instead - the server always reports unread-only counts for
// every feed (including virtual ones), so this override is done entirely
// client-side. Recurses into categories since Starred lives inside the
// "Special"/Lists category, not at the tree's top level.
function withStarredCount(items: ApiFeedTreeItem[], count: number): ApiFeedTreeItem[] {
  return items.map((item) => {
    if (item.type === 'feed' && item.bare_id === -1) {
      return { ...item, unread: count }
    }
    if (item.type === 'category' && item.items) {
      return { ...item, items: withStarredCount(item.items, count) }
    }
    return item
  })
}

// Replaces each label's unread count with its TOTAL article count instead -
// same rationale as withStarredCount above, since native TT-RSS only ever
// reports unread-only counts for labels too.
function withLabelCounts(items: ApiFeedTreeItem[], counts: Record<number, number>): ApiFeedTreeItem[] {
  return items.map((item) => {
    if (item.type === 'feed' && item.bare_id <= -1025) {
      const count = counts[labelDbId(item.bare_id)]
      if (count !== undefined) return { ...item, unread: count }
    }
    if (item.type === 'category' && item.items) {
      return { ...item, items: withLabelCounts(item.items, counts) }
    }
    return item
  })
}

// Replaces the real "All articles" (bare_id -4) row's unread count with the
// total article count instead - same rationale as withStarredCount/
// withLabelCounts above. Must not touch the synthetic "Unread articles"
// virtual row also using bare_id -4 (inserted below), which is
// distinguished by having viewMode 'unread' set - that one should keep
// showing the real unread-only count.
function withAllArticlesCount(items: ApiFeedTreeItem[], count: number): ApiFeedTreeItem[] {
  return items.map((item) => {
    if (item.type === 'feed' && item.bare_id === -4 && item.viewMode !== 'unread') {
      return { ...item, unread: count }
    }
    if (item.type === 'category' && item.items) {
      return { ...item, items: withAllArticlesCount(item.items, count) }
    }
    return item
  })
}

// Overrides the row matching the current feedsStore.selection with
// feedsStore.selectedUnreadCount - the exact same value the header shows -
// so the two can never visibly disagree while that row is selected (see
// selectedUnreadCount's doc comment in stores/feeds.ts for why this used to
// drift: the header applied an optimistic delta for reads/stars taken since
// the last tree fetch, the sidebar only ever showed the raw fetched count).
// Only applies to rows where the header and sidebar already mean the same
// "unread count" metric - Starred/Labels/"All articles" intentionally show
// a TOTAL count in the sidebar instead (see withStarredCount/withLabelCounts/
// withAllArticlesCount above), which selectedUnreadCount doesn't compute for
// those (except Starred, whose formula happens to already match).
function isUnreadCountSelection(sel: import('@/stores/feeds').FeedSelection): boolean {
  if (sel.id === -1 && !sel.isCategory) return false // Starred: total count (formula matches anyway)
  if (!sel.isCategory && sel.id <= -1025) return false // Label: total count
  if (!sel.isCategory && sel.id === -4 && sel.viewMode !== 'unread') return false // "All articles": total count
  return true
}

function withSelectedUnreadCount(
  items: ApiFeedTreeItem[],
  sel: import('@/stores/feeds').FeedSelection,
  count: number,
): ApiFeedTreeItem[] {
  return items.map((item) => {
    if (sel.isCategory) {
      if (item.type === 'category' && item.bare_id === sel.id) return { ...item, unread: count }
    } else if (item.type === 'feed' && item.bare_id === sel.id && (item.viewMode ?? undefined) === (sel.viewMode ?? undefined)) {
      return { ...item, unread: count }
    }
    if (item.type === 'category' && item.items) {
      return { ...item, items: withSelectedUnreadCount(item.items, sel, count) }
    }
    return item
  })
}

const treeWithUnread = computed(() => {
  const withRealCounts = withRealUnreadCounts(tree.value, feedCounters.value, categoryCounters.value)
  const allArticlesFeed = findInTree(withRealCounts, -4)
  const virtual: ApiFeedTreeItem = {
    id: 'virtual-unread',
    name: 'Unread articles',
    unread: allArticlesFeed?.unread ?? 0,
    type: 'feed',
    bare_id: -4,
    icon: false,
    viewMode: 'unread',
  }
  const withVirtual = insertAfter(withRealCounts, -4, virtual)
  const withAllCount = withAllArticlesCount(withVirtual, allArticlesCount.value)
  const starredTotal = Math.max(0, starredCount.value + articlesStore.starredCountDelta)
  const withOverrides = withLabelCounts(withStarredCount(withAllCount, starredTotal), labelCounts.value)

  const sel = feedsStore.selection
  if (sel && isUnreadCountSelection(sel)) {
    return withSelectedUnreadCount(withOverrides, sel, feedsStore.selectedUnreadCount)
  }
  return withOverrides
})

const organizedTree = computed((): TreeRow[] => {
  const result: TreeRow[] = []
  const userCats: ApiFeedTreeItem[] = []

  for (const item of treeWithUnread.value) {
    if (item.type === 'category' && item.bare_id === -1) {
      result.push({ ...item, name: 'Lists' })
    } else if (item.type === 'category' && item.bare_id === -2) {
      result.push({ type: 'divider', id: 'divider-labels', bare_id: -998 })
      result.push(item)
    } else if (item.type === 'category' && item.bare_id >= 0) {
      userCats.push(item)
    } else {
      result.push(item)
    }
  }

  if (userCats.length > 0) {
    const totalUnread = userCats.reduce((sum, c) => sum + (c.unread ?? 0), 0)
    result.push({ type: 'divider', id: 'divider-cats', bare_id: -997 })
    result.push({
      type: 'cat-group',
      id: 'cat-group-categories',
      name: 'Categories',
      bare_id: -996,
      unread: totalUnread,
      items: userCats,
    })
  }

  return result
})

// The Lists shown up front, in this order. The rest (Fresh, Published,
// Archived, Recently read, any other plugin's lists) go under "More",
// collapsed by default. Recently opened is the plugin's virtual feed, whose
// id depends on plugin load order, so it's matched by title.
const MAIN_LISTS: ((f: ApiFeedTreeItem) => boolean)[] = [
  (f) => f.bare_id === -4 && !f.viewMode, // All articles
  (f) => f.bare_id === -4 && f.viewMode === 'unread', // Unread articles
  (f) => f.bare_id === -1, // Starred articles
  (f) => f.bare_id < -128 && f.name === 'Recently opened',
]

function splitLists(items: ApiFeedTreeItem[]): { main: ApiFeedTreeItem[]; more: ApiFeedTreeItem[] } {
  const main: ApiFeedTreeItem[] = []
  for (const matches of MAIN_LISTS) {
    const found = items.find(matches)
    if (found) main.push(found)
  }
  return { main, more: items.filter((f) => !main.includes(f)) }
}

const listsMoreOpen = ref(false)

// Opening a list that's under More (by link or reload) shows it
watch(
  [() => route.fullPath, tree],
  () => {
    const lists = organizedTree.value.find((i) => i.type === 'category' && i.bare_id === -1) as ApiFeedTreeItem | undefined
    if (lists && splitLists(lists.items ?? []).more.some(isFeedSelected)) listsMoreOpen.value = true
  },
  { immediate: true },
)

function isFeedSelected(feed: ApiFeedTreeItem): boolean {
  if (feed.type === 'category') {
    return route.name === 'category' && String(feed.bare_id) === route.params.id
  }
  if (route.name !== 'feed' || String(feed.bare_id) !== route.params.id) return false
  const routeViewMode = (route.query.viewMode as string) || 'all_articles'
  return (feed.viewMode ?? 'all_articles') === routeViewMode
}

onMounted(async () => {
  await feedsStore.loadTree()
  const firstUnread = tree.value.find((i) => i.type === 'category' && i.unread > 0)
  if (firstUnread) openCats.value.add(firstUnread.bare_id)
  else if (tree.value.length > 0) openCats.value.add(tree.value[0]!.bare_id)
})

function toggleCat(id: number) {
  if (openCats.value.has(id)) openCats.value.delete(id)
  else openCats.value.add(id)
}

function selectFeed(item: ApiFeedTreeItem) {
  const query = item.viewMode ? { viewMode: item.viewMode } : {}
  if (item.type === 'category') {
    router.replace({ name: 'category', params: { id: String(item.bare_id) } })
  } else {
    router.replace({ name: 'feed', params: { id: String(item.bare_id) }, query })
  }
  emit('navigate')
}
</script>

<style scoped>
.feed-tree {
  overflow-y: auto;
  overscroll-behavior: contain;
  height: 100%;
  padding: 8px 0;
}

.section-divider {
  height: 1px;
  background: var(--color-border);
  margin: 6px 0;
}

.category-row {
  display: flex;
  align-items: center;
  gap: 6px;
  width: 100%;
  padding: 7px 12px;
  text-align: left;
  font-size: var(--font-size-sm);
  font-weight: 600;
  color: var(--color-text-secondary);
  text-transform: uppercase;
  letter-spacing: 0.05em;
  transition: background var(--transition-fast);
}

.category-row:hover {
  background: var(--color-surface-raised);
  color: var(--color-text-primary);
}

.subcategory-row {
  padding-left: 24px;
}

.subcategory-feeds {
  padding-left: 12px;
}

/* Same box as a FeedItem row, so it lines up with the lists above it */
.more-row {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  padding: 6px 12px 6px 22px;
  text-align: left;
  font-size: var(--font-size-base);
  color: var(--color-text-muted);
  transition: background var(--transition-fast);
}

.more-row:hover {
  background: var(--color-surface-raised);
  color: var(--color-text-primary);
}

.more-feeds {
  padding-left: 12px;
}

.chevron {
  width: 12px;
  height: 12px;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
}

.cat-title {
  flex: 1;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.feed-unread {
  font-size: var(--font-size-sm);
  font-weight: 600;
  color: var(--color-accent);
}
</style>
