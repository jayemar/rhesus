<!--
  Category picker with a "New category..." option at the end. Choosing it
  swaps the select for a name box: Enter (or leaving the box) creates the
  category and selects it, Escape goes back. A name matching an existing
  category, ignoring case, selects that one instead of making a duplicate.

  The root is the select or the input, never a wrapper, so the parent's
  class and scoped styles apply to whichever is showing.

  A parent that saves the choice should await commit() first, so a name
  typed but not yet entered (the user went straight to Save) still counts.
-->
<template>
  <input
    v-if="adding"
    ref="nameInput"
    v-model="newName"
    type="text"
    placeholder="New category name"
    autocomplete="off"
    :disabled="creating"
    :title="error ?? undefined"
    :style="error ? { borderColor: 'var(--color-danger)' } : undefined"
    @keydown.enter.prevent="commit().catch(() => {})"
    @keydown.escape.prevent.stop="cancel()"
    @input="error = null"
    @blur="commit().catch(() => {})"
  />
  <select v-else :value="modelValue" @change="onChange">
    <option :value="0">Uncategorized</option>
    <option v-for="c in allCategories" :key="c.id" :value="c.id">{{ c.title }}</option>
    <option :value="NEW">New category…</option>
  </select>
</template>

<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { createCategory } from '@/api/feeds'
import type { ApiCategory } from '@/types/api'

const props = defineProps<{ modelValue: number; categories: ApiCategory[] }>()
const emit = defineEmits<{ 'update:modelValue': [id: number] }>()

const NEW = -1

const adding = ref(false)
const creating = ref(false)
const newName = ref('')
const error = ref<string | null>(null)
const nameInput = ref<HTMLInputElement | null>(null)
// Categories made here, until the parent's list is reloaded
const created = ref<ApiCategory[]>([])

const allCategories = computed(() => {
  const known = new Set(props.categories.map((c) => c.id))
  return [...props.categories, ...created.value.filter((c) => !known.has(c.id))]
    .filter((c) => c.id > 0)
    .sort((a, b) => a.title.localeCompare(b.title))
})

async function onChange(event: Event) {
  const select = event.target as HTMLSelectElement
  const id = Number(select.value)
  if (id !== NEW) {
    emit('update:modelValue', id)
    return
  }
  // Keep showing the current choice until the new one exists
  select.value = String(props.modelValue)
  newName.value = ''
  adding.value = true
  await nextTick()
  nameInput.value?.focus()
}

function cancel() {
  adding.value = false
  newName.value = ''
  error.value = null
}

let pending: Promise<void> | null = null

// Creates the typed category, if any, and selects it. Rejects if that
// fails, leaving the name in the box marked with the error.
function commit(): Promise<void> {
  if (!adding.value) return Promise.resolve()
  // Already failed for this name: don't retry on every blur
  if (error.value) return Promise.reject(new Error(error.value))
  pending ??= (async () => {
    const name = newName.value.trim()
    if (!name) {
      cancel()
      return
    }
    creating.value = true
    try {
      const existing = allCategories.value.find((c) => c.title.toLowerCase() === name.toLowerCase())
      const cat = existing ?? await createCategory(name)
      if (!existing) created.value.push(cat)
      emit('update:modelValue', cat.id)
      cancel()
    } catch (e) {
      // Stay in the box so the name isn't lost
      error.value = `Couldn't create the category: ${e instanceof Error ? e.message : e}`
      throw e
    } finally {
      creating.value = false
    }
  })().finally(() => { pending = null })
  return pending
}

defineExpose({ commit })
</script>
