<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import DemoLayout from '@/Layouts/DemoLayout.vue'

defineOptions({ layout: DemoLayout })
</script>

<template>
  <Head title="Records" />

  <div class="flex flex-col gap-6">
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-(--demo-border) pb-5">
      <div class="max-w-2xl">
        <div class="flex flex-wrap items-center gap-2.5">
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            Committed records
          </h1>
          <span class="rounded-md border border-(--demo-border) bg-(--demo-surface-inset) px-2 py-0.5 text-xs font-medium text-slate-700 dark:text-slate-300">
            Wave 0 shell
          </span>
        </div>
        <p class="mt-1.5 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
          Review records saved through the model importer and inspect field-level bounding-box provenance back to the source scan.
          Interactive provenance verification wires in Phase 1.
        </p>
      </div>

      <Link
        href="/importer"
        class="ocr-focus-ring inline-flex items-center rounded-lg border border-(--demo-border) bg-(--demo-surface) px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-100 dark:text-slate-100 dark:hover:bg-slate-800"
      >
        Open importer
      </Link>
    </header>

    <section aria-label="Committed records table preview" class="demo-workspace-surface overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full min-w-[600px] border-collapse text-left text-sm">
          <thead class="border-b border-(--demo-border) bg-(--demo-surface-inset) text-xs font-semibold text-slate-700 dark:text-slate-300">
            <tr>
              <th scope="col" class="px-5 py-3">Reference</th>
              <th scope="col" class="px-5 py-3">Relation matches</th>
              <th scope="col" class="px-5 py-3">Validation state</th>
              <th scope="col" class="px-5 py-3">Source provenance</th>
              <th scope="col" class="px-5 py-3">Committed</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td colspan="5" class="px-5 py-10 text-center">
                <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                  No committed records displayed yet
                </p>
                <p class="mx-auto mt-1 max-w-md text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                  Phase 1 populates this ledger from committed extractions and links each field to its highlighted source rectangle.
                </p>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>
