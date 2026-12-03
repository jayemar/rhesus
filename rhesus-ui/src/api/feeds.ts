import { call, getSid, ApiError } from './client'
import type { ApiFeedTreeItem, ApiFeed, ApiCategory } from '@/types/api'

export async function getFeedTree(): Promise<ApiFeedTreeItem[]> {
  const res = await call<{ categories: { identifier: string; label: string; items: ApiFeedTreeItem[] } }>(
    'getFeedTree',
    { include_empty: false },
  )
  return res.categories.items ?? []
}

// Subscribed feeds only. TT-RSS's "all feeds" also lists plugin virtual feeds
// (like "Recently opened"), which have negative ids and no feed_url.
export async function getAllFeeds(): Promise<ApiFeed[]> {
  const feeds = await call<ApiFeed[]>('getFeeds', { cat_id: -3, unread_only: false, include_nested: false })
  return feeds.filter((f) => f.id > 0)
}

export async function getStarredCount(): Promise<number> {
  const res = await call<{ count: number }>('getStarredCount')
  return res.count
}

export async function getLabelCounts(): Promise<Record<number, number>> {
  const res = await call<{ counts: Record<number, number> }>('getLabelCounts')
  return res.counts
}

export async function getAllArticlesCount(): Promise<number> {
  const res = await call<{ count: number }>('getAllArticlesCount')
  return res.count
}

export interface FeedCounters {
  feeds: Record<number, number>
  categories: Record<number, number>
}

// getFeedTree's own "unread" field is a real number only for the hardcoded
// virtual feeds under "Special" (All articles, Starred, etc.) - for every
// ordinary subscribed feed or user category it's a bogus -1 sentinel
// (confirmed directly against this server's own getFeedTree response).
// TT-RSS's native web client never reads unread counts from getFeedTree at
// all - it always cross-references this separate getCounters call instead,
// which is what actually computes real per-feed/per-category unread totals.
// Feed and category ids share the same positive-integer namespace, so a
// counters entry only means "category" when its `kind` field says so;
// entries with no `kind` cover everything else (ordinary feeds, labels,
// and the virtual system feeds alike).
export async function getCounters(): Promise<FeedCounters> {
  const res = await call<Array<{ id?: number | string; counter?: number; kind?: string }>>('getCounters')
  const feeds: Record<number, number> = {}
  const categories: Record<number, number> = {}
  for (const c of res) {
    if (typeof c.id !== 'number' || typeof c.counter !== 'number') continue
    if (c.kind === 'cat') categories[c.id] = c.counter
    else feeds[c.id] = c.counter
  }
  return { feeds, categories }
}

export async function getAllCategories(): Promise<ApiCategory[]> {
  return call<ApiCategory[]>('getCategories', { include_empty: true })
}

// Creates a top-level category, or returns the existing one with that title
// (ignoring case). Rhesus plugin API - the core API has no call for this.
export async function createCategory(title: string): Promise<ApiCategory> {
  const res = await call<{ id: number; title: string }>('createCategory', { title })
  return { id: res.id, title: res.title, unread: 0 }
}

export async function deleteFeed(feedId: number): Promise<void> {
  await call('unsubscribeFeed', { feed_id: feedId })
}

export interface SubscribeResult {
  code: number
  feed_id?: number
  message?: string
  feeds?: Record<string, string>
}

export async function addFeed(feedUrl: string, categoryId: number): Promise<SubscribeResult> {
  const res = await call<{ status: SubscribeResult }>('subscribeToFeed', { feed_url: feedUrl, category_id: categoryId })
  return res.status
}

export async function editFeed(
  feedId: number,
  params: { title?: string; feed_url?: string; site_url?: string; cat_id?: number; update_interval?: number; note?: string },
): Promise<void> {
  await call('editFeed', { feed_id: feedId, ...params })
}

export async function getFeedNotes(): Promise<Record<number, string>> {
  const res = await call<{ notes: Record<number, string> }>('getFeedNotes')
  return res.notes ?? {}
}

// TT-RSS core's own getFeeds API doesn't return site_url at all, even
// though it's a real ttrss_feeds column - this is a Rhesus-owned endpoint
// filling that gap, mirroring getFeedNotes()'s shape.
export async function getFeedSiteUrls(): Promise<Record<number, string>> {
  const res = await call<{ urls: Record<number, string> }>('getFeedSiteUrls')
  return res.urls ?? {}
}

// Uses a standalone endpoint rather than the JSON API's call() helper: the
// sid-token API only accepts JSON bodies, but a file upload needs
// multipart/form-data. See rhesus_settings/upload_icon.php for why this is
// its own script rather than a plugin API method.
export async function uploadFeedIcon(feedId: number, file: File): Promise<void> {
  const sid = getSid()
  const fd = new FormData()
  if (sid) fd.append('sid', sid)
  fd.append('feed_id', String(feedId))
  fd.append('icon_file', file)

  const res = await fetch('/tt-rss/plugins.local/rhesus_settings/upload_icon.php', {
    method: 'POST',
    body: fd,
  })
  if (!res.ok) {
    throw new ApiError('HTTP_ERROR', `HTTP ${res.status}`)
  }
  const json = await res.json()
  if (json.status !== 0) {
    throw new ApiError(json.content?.error ?? 'UNKNOWN_ERROR', json.content?.detected_type)
  }
}

export async function removeFeedIcon(feedId: number): Promise<void> {
  await call('removeFeedIcon', { feed_id: feedId })
}

// Alternative to uploadFeedIcon() for when you have a link to an icon
// rather than a local file - the server fetches the URL itself (see
// rhesus_settings's fetchIconFromUrl(), including why this can't just be a
// browser-side fetch() of the URL: most icon hosts don't send CORS headers
// permitting cross-origin reads).
export async function fetchIconFromUrl(feedId: number, url: string): Promise<void> {
  await call('fetchIconFromUrl', { feed_id: feedId, url })
}

// Finds the favicon on a site's pages and sets it as the feed's icon (see
// rhesus_settings's site_icon_finder.php). url defaults, server-side, to
// the feed's site URL.
export async function findSiteIcon(feedId: number, url?: string): Promise<void> {
  await call('findSiteIcon', url ? { feed_id: feedId, url } : { feed_id: feedId })
}

export async function importOpml(content: string): Promise<void> {
  await call('importOpml', { content })
}

export interface FeedChoice {
  url: string
  title: string
  // The newest item's title - feeds of one site often share a title.
  sample?: string
}

// Either the feed to subscribe to, or several for the user to pick from.
export async function resolveSubscribeUrl(url: string): Promise<{ url?: string; choices?: FeedChoice[]; discovered: boolean }> {
  return call<{ url?: string; choices?: FeedChoice[]; discovered: boolean }>('resolveSubscribeUrl', { url })
}

export interface FeedPreviewItem {
  title: string
  link: string
  date: number | null
  description: string
}

export interface FeedPreview {
  title: string
  link: string
  items: FeedPreviewItem[]
}

export async function previewFeed(url: string): Promise<FeedPreview> {
  return call<FeedPreview>('previewFeed', { url })
}

export async function refreshFeed(feedId: number): Promise<void> {
  await call('updateFeed', { feed_id: feedId })
}

// Logs a subscribe event to the feed_subscription_log plugin, reusing
// whatever note was already entered in the Add Feed flow - see
// feed_subscription_log/init.php's logFeedSubscribed().
export async function logFeedSubscribed(feedId: number, note?: string): Promise<void> {
  await call('logFeedSubscribed', { feed_id: feedId, note: note ?? '' })
}

// Stashes an unsubscribe reason/note so feed_subscription_log's
// hook_unsubscribe_feed() can pick it up when the subsequent unsubscribeFeed
// call triggers it - see feed_subscription_log/init.php's logUnsubscribeReason().
export async function logUnsubscribeReason(feedId: number, reason?: string, note?: string): Promise<void> {
  await call('logUnsubscribeReason', { feed_id: feedId, reason: reason ?? '', note: note ?? '' })
}
