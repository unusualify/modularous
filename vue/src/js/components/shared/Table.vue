<template>
  <v-sheet fluid v-resize="onResize"
    :border="isTitleOutside ? false : (isCardLayout ? 'sm' : undefined)"
    :rounded="isTitleOutside ? 0 : (isCardLayout ? 'lg' : undefined)"
    :class="[
      noFullScreen || isTitleOutside ? 'd-flex flex-column flex-grow-1 min-height-0' : '',
      isTitleOutside
        ? 'bg-transparent ue-table-layout--title-outside'
        : (isCardLayout ? 'bg-surface elevation-0 overflow-hidden ue-table-layout--card' : surfaceClasses),
    ]"
    :style="noFullScreen || isTitleOutside
      ? 'min-height: 0; max-height: 100%;'
      : ($vuetify.display.lgAndUp ? 'max-height: calc(100vh - 48px)' : 'max-height: calc(100vh - 24px - 64px)')"
    >
      <ActiveTableItem
        class=""
        v-model="activeTableItem"
        v-bind="$lodash.pick(this.$props ?? {}, ['name', 'fullWidthWrapper'])"
        :table-headers="Object.values($lodash.omitBy(this.headers, 'actions'))"
        :item-data="activeItemConfiguration"
        @toggle="hideTable= $event"
      >
      </ActiveTableItem>
      <v-data-table-server
        v-if="!hideTable"
        :class="[
          'bg-transparent',
          $store.getters.isSuperAdmin && showSelect ? 'ue-table--has-row-select' : '',
          controlsPosition === 'bottom' || $vuetify.display.smAndDown ? 'ue-datatable--bottom-controls' : '',
          fixedLastColumn && (!isCardLayout || headersForDataTable.at(-1)?.key === 'actions') ? 'ue-datatable--fixed-last-column' : '',
          fullWidthWrapper ? '' : 'ue-table--narrow-wrapper',
          hideBorderRow && !isCardLayout ? 'ue-datatable--no-border-row' : '',
          isDraggableActive ? 'ue-table--draggable' : '',
          options.groupBy?.length ? 'ue-table--has-group-by' : '',
          roundedRows && !isCardLayout ? 'ue-datatable--rounded-row' : '',
          isCardLayout ? 'ue-table--card' : '',
          isTitleOutside
            ? 'ue-table--title-outside d-flex flex-column flex-grow-1 min-height-0'
            : (isCardLayout
              ? (noFullScreen ? 'ue-table--card-inside d-flex flex-column flex-grow-1 min-height-0' : 'ue-table--card-inside h-100')
              : (noFullScreen ? 'px-4 d-flex flex-column flex-grow-1 min-height-0' : 'px-4 h-100')),
          striped ? 'ue-datatable--striped' : '',
          transparentBody ? 'ue-table--transparent-body' : '',
          tableClasses,
        ]"
        id="ue-table"

        :headers="headersForDataTable"
        :fixed-header="fixedHeader"

        :sticky="sticky"
        :items="elements"
        :hover="true"

        :items-per-page-options="itemsPerPageOptions"
        :items-per-page="options.itemsPerPage"
        :search="options.search"
        :page="options.page"

        :items-length="totalNumberOfElements"
        :item-title="titleKey"
        ref="datatable"

        :height="isTitleOutside
          ? undefined
          : (noFullScreen
            ? '100%'
            : (windowSize.y - 64 - 48 - 59 - (hideTableFooter ? 0 : 76) - ($vuetify.display.mdAndDown ? 80 : 0)))"

        :hide-default-header="hideHeaders || ($vuetify.display.smAndDown && !showMobileHeaders)"
        :hide-default-body="isDraggableActive"
        :hide-default-footer="hideTableFooter"
        :multi-sort="multiSort"
        :must-sort="mustSort"
        :group-by="options.groupBy"
        :density="tableDensity ?? 'comfortable'"
        :disable-sort="disableSort"
        :loading="isTableBusy"
        :loading-text="$t('Loading... Please wait')"

        :Xmobile="$vuetify.display.smAndDown"
        :mobile-breakpoint="mobileBreakpoint"

        :show-select="$store.getters.isSuperAdmin && showSelect"
        :item-selectable="() => !isTableBusy"
        item-value="id"
        v-model="selectedItems"
        :row-props="dataTableRowProps"

        @update:options="changeOptions($event)"
      >
      <!-- v-model:options="options" -->
        <template v-slot:top="{ someSelected }">
          <v-toolbar
            v-bind="toolbarOptions"
            :class="[
              isTitleOutside ? 'ue-table__toolbar--outside' : (isCardLayout ? 'ue-table__toolbar--card' : 'pt-3'),
              $vuetify.display.smAndUp ? 'd-flex' : '',
            ]"
          >
            <!-- table title -->
            <div
              :class="[
                controlsPosition === 'bottom' || $vuetify.display.smAndDown ? '' : 'h-100 d-flex flex-column',
              ]"
              style="min-width: 33%;"
            >
              <!-- title -->
              <ue-title
                v-bind="tableTitleAttributes"
                :text="tableTitle"
              />
              <!-- subtitle -->
              <ue-title
                v-if="tableSubtitle"
                v-bind="tableSubtitleAttributes"
                :text="tableSubtitle"
              />
            </div>

            <v-divider v-if="controlsPosition === 'bottom' || $vuetify.display.smAndDown" class="my-2"></v-divider>

            <!-- table controls -->
            <v-slide-x-transition :group="true">
              <div
                key='table-controls'
                :class="[
                  'ue-table__controls d-flex ga-2 align-md-center',
                  controlsPosition === 'bottom' || $vuetify.display.smAndDown ? 'mb-2' : 'ue-table__controls--inline justify-end',
                  $vuetify.display.smAndDown ? 'flex-column' : '',
                ]"
              >
                <template v-if="someSelected">
                  <!-- bulk actions -->
                  <template v-for="(action, k) in bulkActions" :key="k">
                    <v-btn
                      v-if="$can(action.name, permissionName)"
                      v-bind="filterBtnOptions"
                      :append-icon="false"
                      :prepend-icon="(action.icon ? action.icon : `$${action.name}`)"
                      :text="window.__headline(action.name)"
                      :color="action.color ?? 'primary'"
                      :disabled="isTableBusy"
                      @click="itemAction(action, action.name)"
                      v-tooltip="$lodash.startCase(action.name)"
                    />
                  </template>
                </template>
                <template v-else>
                  <!-- search field -->
                  <v-text-field
                    v-if="!hideSearchField && hasSearchableHeader"
                    id="search-field"
                    ref="searchField"
                    v-model="searchModel"
                    variant="outlined"
                    :append-inner-iconx="searchModel !== search ? 'mdi-magnify' : null"
                    hide-details
                    density="compact"
                    single-line
                    :rounded="isCardLayout ? 'xl' : undefined"
                    :placeholder="searchPlaceholder"
                    :class="[
                      'ue-table__search',
                      controlsPosition === 'bottom' || !$vuetify.display.xs ? 'flex-sm-grow-1' : '',
                    ]"
                    :style="[
                      'display: inline',
                      // controlsPosition === 'top' || $vuetify.display.smAndDown ? 'max-width: 300px' : '',
                      'min-width: 200px',
                      !(controlsPosition === 'bottom' || $vuetify.display.smAndDown) ? `max-width: ${isCardLayout ? 300 : 250}px` : '',
                    ]"
                    @click:append-inner="searchItems"
                    :disabled="isTableBusy"
                    @keydown.enter="searchItems"

                  >
                    <template #append-inner>
                      <v-btn :disabled="searchModel === search" icon="mdi-magnify" :aria-label="$t('fields.search')" variant="plain" size="compact" color="grey-darken-5" rounded @click="searchItems()" />
                    </template>
                  </v-text-field>

                  <!-- <v-spacer v-else-if="hideSearchField"></v-spacer> -->
                  <!-- <v-spacer v-if="$vuetify.display.mdAndUp && !(!hideSearchField && hasSearchableHeader)"></v-spacer> -->

                  <TableActions
                    :class="$vuetify.display.mdAndUp ? 'flex-grow-0 ue-table__actions' : ''"
                    :actions="actions"
                    @action-complete="handleFormActionComplete"
                    @update:loading="setActionsLoading"
                  >
                    <template #prepend>
                      <!-- filter menu -->
                      <v-menu>
                        <template v-slot:activator="{ props }">
                          <!-- filter button -->
                          <v-btn v-if="mainFilters.length > 0 && !hideFilters"
                            id="filter-btn-activator"
                            v-bind="{...filterBtnOptions, ...filterBtnTitle, ...props}"
                            :disabled="isTableBusy"
                            :icon="$vuetify.display.smAndDown ? filterBtnOptions['prepend-icon'] : null"
                            :Xtext="$vuetify.display.smAndDown ? null : filterBtnTitle['text']"
                            :text="filterBtnTitle['text']"
                            :prepend-icon="$vuetify.display.smAndDown ? null : filterBtnOptions['prepend-icon']"
                            :block="$vuetify.display.smAndUp ? false : (filterBtnOptions['block'] ?? false)"
                            :density="$vuetify.display.smAndDown ? 'compact' : (filterBtnOptions['density'] ?? 'comfortable')"

                          />
                        </template>
                        <v-list>
                          <v-list-item
                            v-for="(filter, index) in mainFilters"
                            :key="index"
                            v-on:click.prevent="changeFilter(filter.slug)"
                            :class="[
                              filter.slug === activeFilterSlug ? 'bg-primary' : '',
                              filter.class ?? ''
                            ]"
                          >
                            <v-list-item-title>{{ filter.name + '(' + filter.number+ ')' }} </v-list-item-title>
                          </v-list-item>
                        </v-list>
                      </v-menu>

                      <div v-if="isCardLayout" :data-ue-advanced-filter="id" style="display: contents" />
                    </template>
                    <template #append>
                      <!-- create button -->
                      <v-btn v-if="$can('create', permissionName) && !noForm && !someSelected && createOnModal"
                        v-bind="addBtnOptions"
                        :disabled="isTableBusy"
                        @click="createForm"
                        :icon="$vuetify.display.smAndDown ? addBtnOptions['prepend-icon'] : null"
                        :text="$vuetify.display.smAndDown ? null : addBtnTitle"
                        :prepend-icon="$vuetify.display.smAndDown || isCardLayout ? null : addBtnOptions['prepend-icon']"
                        :density="$vuetify.display.smAndDown ? 'compact' : (addBtnOptions['density'] ?? 'comfortable')"
                      />
                    </template>
                  </TableActions>
                </template>
              </div>
            </v-slide-x-transition>
          </v-toolbar>

          <!-- Loading Progress Bar and Divider -->
          <v-progress-linear
            v-if="hideHeaders && isTableBusy"
            class="w-100 mb-4 mt-2"
            color="success"
            indeterminate
            reverse
          ></v-progress-linear>

          <v-divider v-else-if="controlsPosition === 'top' && $vuetify.display.mdAndUp && !isCardLayout" class="mb-2 mt-2"></v-divider>

          <div :class="['d-flex', isCardLayout ? 'ue-table__advanced-filter-row' : 'mb-2']">
            <!-- advanced filter menu -->
            <!-- Active filters chips (place this before or after the filter button) -->
            <Teleport defer :to="`[data-ue-advanced-filter='${id}']`" :disabled="!isCardLayout || someSelected">
              <v-menu
                v-model="advancedFilterMenuOpen"
                :close-on-content-click="false"
                location="end"
              >
                <template v-slot:activator="{ props }">
                  <!-- advanced filter button -->
                  <v-btn
                    v-if="Object.keys(advancedFilters).length > 0 && !hideAdvancedFilters"
                    id="advanced-filter-btn"
                    v-bind="{...filterBtnOptions, ...filterBtnTitle, ...props}"
                    :disabled="isTableBusy"
                    :icon="$vuetify.display.smAndDown ? 'mdi-filter-variant' : null"
                    :text="$vuetify.display.smAndDown ? null : $t('Filters')"
                    :prepend-icon="$vuetify.display.smAndDown ? null : 'mdi-filter-variant'"
                    :block="$vuetify.display.mdAndUp ? false : (filterBtnOptions['block'] ?? false)"
                    :density="$vuetify.display.smAndDown ? 'compact' : (filterBtnOptions['density'] ?? 'comfortable')"
                  >
                    <!-- Active filter count badge -->
                    <template v-if="activeFilterCount > 0" v-slot:append>
                      <v-badge
                        :content="activeFilterCount"
                        color="error"
                        inline
                      />
                    </template>
                  </v-btn>
                </template>

                <v-card
                  min-width="40vw"
                  max-width="50vw"
                  :min-height="$vuetify.display.smAndDown ? '60vh' : undefined"
                >
                  <!-- Header with close button -->
                  <v-card-title class="d-flex align-center justify-space-between">
                    <div class="d-flex flex-column">
                      <span>{{ $t('Filters') }}</span>
                      <!-- <div v-if="activeFilterCount > 0" class="text-body-small text-medium-emphasis flex-grow-1 flex-shrink-0">
                        {{ $t('{count} active filter(s)', { count: activeFilterCount }) }}
                      </div> -->
                    </div>
                    <v-btn
                      icon="mdi-close"
                      variant="text"
                      size="small"
                      @click="advancedFilterMenuOpen = false"
                    />
                  </v-card-title>

                  <v-divider />

                  <!-- Filter content with categorized sections -->
                  <v-card-text class="pa-0">
                    <v-expansion-panels
                      v-model="expandedPanels"
                      multiple
                      variant="accordion"
                    >
                      <v-expansion-panel
                        v-for="(filters, category) in advancedFilters"
                        :key="category"
                        :value="category"
                      >
                        <!-- Category header -->
                        <v-expansion-panel-title>
                          <div class="d-flex align-center justify-space-between w-100 pr-4">
                            <span class="text-body-large font-weight-medium">
                              {{ getCategoryLabel(category) }}
                            </span>
                            <v-chip
                              v-if="getActiveCategoryFilterCount(category) > 0"
                              size="small"
                              color="primary"
                              variant="flat"
                            >
                              {{ getActiveCategoryFilterCount(category) }}
                            </v-chip>
                          </div>
                        </v-expansion-panel-title>

                        <!-- Category filters -->
                        <v-expansion-panel-text>
                          <v-row density="compact">
                            <v-col
                              v-for="(filter, index) in filters"
                              :key="`${category}-${index}`"
                              cols="12"
                              :md="filter.fullWidth ? 12 : 6"
                            >
                              <component
                                :is="`v-${filter.type}`"
                                v-bind="filter.componentOptions"
                                v-model="filter.selecteds"
                                :density="filter.componentOptions?.density ?? 'comfortable'"
                                hide-details="auto"
                              />
                            </v-col>
                          </v-row>
                        </v-expansion-panel-text>
                      </v-expansion-panel>
                    </v-expansion-panels>

                    <!-- Empty state -->
                    <div
                      v-if="Object.keys(advancedFilters).length === 0"
                      class="text-center pa-8 text-medium-emphasis"
                    >
                      <v-icon size="64" class="mb-4">mdi-filter-off</v-icon>
                      <p>{{ $t('No filters available') }}</p>
                    </div>
                  </v-card-text>

                  <v-divider />

                  <!-- Footer actions -->
                  <!-- flexcolumn on mobile -->
                  <v-card-actions class="px-4 py-3 d-flex justify-end flex-column flex-sm-row">
                    <!-- Active filters summary -->
                    <v-btn
                      :text="$t('Clear All')"
                      variant="text"
                      :disabled="activeFilterCount === 0"
                      @click="resetAdvancedFilter"
                    />

                    <v-btn
                      color="primary"
                      :text="$t('Apply Filters')"
                      variant="elevated"
                      @click="changeAdvancedFilter"
                    />
                    <div class="d-flex ga-2 flex-grow-0 flex-shrink-1">
                    </div>
                  </v-card-actions>
                </v-card>
              </v-menu>
            </Teleport>
            <div v-if="activeFilterCount > 0" class="d-flex flex-wrap ga-2 mb-2 ml-2">
              <template v-for="(categoryFilters, category) in activeAdvancedFilters" :key="category">
                <v-chip
                  v-for="(value, slug) in categoryFilters"
                  :key="`${category}-${slug}`"
                  x-closable
                  size="small"
                  color="primary"
                  variant="tonal"
                  >
                  <!-- @click:close="removeFilter(category, slug)" -->
                  <span class="text-body-small">
                    {{ getFilterLabel(category, slug) }}:
                    <strong>{{ formatFilterValue(category, slug) }}</strong>
                  </span>
                </v-chip>
              </template>

              <v-btn
                v-if="activeFilterCount > 1"
                size="small"
                variant="text"
                color="error"
                @click="resetAdvancedFilter"
              >
                {{ $t('Clear All') }}
              </v-btn>
            </div>
          </div>

          <!-- form modal -->
          <ue-modal v-if="!embeddedForm"
            ref="formModal"
            v-model="formActive"

            transition="dialog-bottom-transition"
            :fullscreen="false"
            width-type="md"
            v-bind="formModalAttributes"
          >
            <template v-slot:body="formModalBodyScope">
              <v-card class="fill-height d-flex flex-column py-4">
                <ue-form
                  ref="UeForm"
                  :border="false"

                  form-class="px-4"
                  fill-height
                  scrollable
                  has-divider
                  no-default-form-padding

                  :modelValue="editedItem"
                  v-bind="formAttributes"
                  :title="{
                    ...formAttributes.title ?? {},
                    text: formTitle,
                  }"
                  :schema="formSchema"
                  :subtitle="formSubtitle"
                  :isEditing="editedIndex > -1"
                  :languages="languages"
                  :style="formModalBodyScope.isFullActive ? 'height: 95vh !important;' : 'max-height: 70vh !important;'"
                  :actions="formActions"
                  :actionUrl="editedIndex > -1 ? endpoints.update.replace(':id', editedItem.id) : endpoints.store"
                  has-submit
                  :button-text="editedIndex > -1 ? $t('fields.update') : $t('fields.create')"
                  @action-complete="handleFormActionComplete"
                  @submitted="handleFormSubmission"
                >

                  <template v-slot:header.left="headerLeftScope" v-if="$slots['form.header.left']">
                    <slot name="form.header.left" v-bind="headerLeftScope">
                      {{ headerLeftScope.title }}
                    </slot>
                  </template>

                  <template v-slot:header.right>
                    <slot name="form.header.right">
                      <div class="d-flex align-start">
                        <v-btn :icon="formModalBodyScope.isFullActive ? 'mdi-fullscreen-exit' : 'mdi-fullscreen'" variant="plain" color="grey-darken-5" size="compact" @click="formModalBodyScope.toggleFullscreen()"/>
                        <v-btn icon="$close" variant="plain" size="compact" color="grey-darken-5" rounded @click="closeForm()" />
                      </div>
                    </slot>
                  </template>

                  <template v-if="$slots['form.top']" v-slot:top="topScope">
                    <slot name="form.top" v-bind="topScope">

                    </slot>
                  </template>

                  <template v-if="$slots['form.bottom']" v-slot:bottom="bottomScope">
                    <slot name="form.bottom" v-bind="bottomScope">

                    </slot>
                  </template>

                  <template v-if="$slots['form.right.top']" v-slot:right.top="rightScope">
                    <slot name="form.right.top" v-bind="rightScope">

                    </slot>
                  </template>
                  <template v-if="$slots['form.right.middle']" v-slot:right.middle="rightScope">
                    <slot name="form.right.middle" v-bind="rightScope">

                    </slot>
                  </template>
                  <template v-if="$slots['form.right.bottom']" v-slot:right.bottom="rightScope">
                    <slot name="form.right.bottom" v-bind="rightScope">

                    </slot>
                  </template>

                  <template v-slot:top="formTopScope">
                    <slot name="form.top" v-bind="formTopScope">

                    </slot>
                  </template>

                  <template v-if="$slots['form.actions.prepend']" v-slot:actions.prepend="actionsScope">
                    <slot name="form.actions.prepend" v-bind="actionsScope">

                    </slot>
                  </template>

                  <template v-if="$slots['form.actions.append']" v-slot:actions.append="actionsScope">
                    <slot name="form.actions.append" v-bind="actionsScope">

                    </slot>
                  </template>

                </ue-form>
              </v-card>
            </template>
          </ue-modal>

          <!-- embeddedform modal -->
          <div class="ue-table-top__wrapper">
            <div v-if="embeddedForm && !noForm" class=""
              :style="formStyles">
              <v-expand-transition>
                <v-card class="mb-theme" elevation="4" v-if="formActive">
                  <ue-form
                    :border="false"

                    has-submit
                    button-text="save"
                    :title="formTitle"
                    ref="form"
                    :isEditing="editedIndex > -1"
                  >
                    <template v-slot:header.left="headerLeftScope">
                      <slot name="form.header.left" v-bind="headerLeftScope">
                        {{ headerLeftScope.title }}
                      </slot>
                    </template>
                    <template v-slot:headerCenter>

                    </template>
                    <template v-slot:header.right>
                      <v-btn class="" variant="text" icon="$close" density="compact"
                        @click="closeForm()"
                      ></v-btn>
                    </template>
                  </ue-form>
                </v-card>
              </v-expand-transition>
            </div>

            <!-- dialog modal -->
            <ue-modal v-model="modals['dialog'].active"
              :ref="modals['dialog'].ref"
              :transition="'dialog-bottom-transition'"
              :width-type="'sm'"

              v-bind="modals['dialog'].modalAttributes ?? {}"
            >
            </ue-modal>

            <!-- show modal -->
            <ue-modal v-if="modals['show'].active"
              :ref="modals['show'].ref"
              v-model="modals['show'].active"
              :transition="modals['show'].transition || 'dialog-bottom-transition'"
              :width-type="modals['show'].widthType || 'lg'"
              :persistent="modals['show'].persistent"
              :description="modals['show'].description"
              :title="modals['show'].title"
              has-fullscreen-button
              has-close-button
              no-confirm-button
              has-title-divider
              cancel-text="Close"
              :reject-button-attributes="{
                variant: 'elevated',
                color: 'primary',
              }"
              scrollable
            >
              <template v-slot:body.description>
                <div>
                  <ue-recursive-data-viewer
                    :data="modals['show'].data"
                    :all-array-items-open="false"
                    :all-array-items-closed="false"
                  />
                </div>
              </template>
            </ue-modal>

            <!-- custom form modal -->
            <ue-modal v-model="customFormModalActive"
              ref="customFormModal"
              width-type="lg"
              persistent
              description-body-class="d-flex flex-column fill-height w-100 pa-4"
              no-default-body-padding
              no-actions
              has-close-button
              scrollable
              v-bind="customFormModalAttributes"
            >
              <!-- <slot name="systembar">
                test
              </slot> -->
              <template v-slot:body.description>
                <ue-form
                  ref="customForm"
                  :border="false"

                  v-model="customFormModel"
                  :title="null"
                  fill-height
                  scrollable
                  no-default-form-padding
                  style="height: 80vh !important;"
                  v-bind="customFormAttributes"
                  :languages="languages"
                >
                  <!-- <template v-slot:header.right>
                    <v-btn class="ml-auto" variant="text" icon="$close" density="compact" color="deafult"
                      @click="customFormModalActive = false"
                    ></v-btn>
                  </template> -->
                </ue-form>
              </template>
            </ue-modal>

          </div>

        </template>

        <!-- MARK: DATA-ITERATOR BODY -->
        <template v-slot:body="{ items }" v-if="hasCustomRow" class="ue-datatable__container">
          <v-row no-gutters>
            <v-col
              v-for="(element, i) in items"
              :key="element.id"
              v-bind="customRow.col"
            >
            <!-- // TODO - check if its empty -->
              <component
                :is="`ue-${customRow.name}`"
                :key="element.id"
                :name="name"
                :permissionPrefix="permissionName"
                :titlePrefix="titlePrefix"
                :titleKey="titleKey"

                :item="element"
                :headers="headers"
                :rowActions="rowActions"
                @click-action="itemAction"
              >

                <template v-slot:actions>
                  <div>
                    <div class="d-flex flex-wrap ga-2 justify-sm-end ml-n2 ml-md-0">
                      <template v-for="(action, k) in rowActions" :key="k">
                        <v-tooltip
                          v-if="itemHasAction(element, action)"
                          :text="$t( action.label ?? $headline(action.name) )"
                          location="top"
                          >
                          <template v-slot:activator="{ props }">
                            <v-btn
                              v-bind="props"
                              :disabled="isTableBusy"
                              :text="action.forceLabel ? $t( action.label ?? $headline(action.name) ) : null"
                              :variant="action.variant ?? 'elevated'"
                              :density="action.density ?? (action.forceLabel ? 'comfortable' : 'compact')"
                              :size="action.size ?? (action.forceLabel ? 'default' : 'default')"
                              :icon="action.forceLabel ? null : (action.icon ? action.icon : '$' + action.name)"
                              :color="action.color ?? 'primary'"
                              :rounded="action.forceLabel ? null : true"
                              @click="itemAction(element, action)"
                              class="text-capitalize"
                            />
                          </template>
                        </v-tooltip>
                      </template>
                    </div>
                  </div>
                </template>
              </component>
              <v-divider v-if="i < items.length - 1 && !transparentBody" />
            </v-col>
          </v-row>
        </template>

        <!-- MARK PAGINATION BUTTONS -->
        <template v-if="hideTableFooter" v-slot:bottom="{page, pageCount}">
        </template>
        <template
          v-else-if="isCardLayout && !$vuetify.display.smAndDown && paginationOptions.footerComponent !== 'infiniteScroll'"
          v-slot:bottom
        >
          <TablePaginationFooter
            class="ue-table__footer"
            :hide-items-per-page="!isTitleOutside"
            :hide-page-info="!isTitleOutside"
            :justify="isTitleOutside ? 'end' : 'center'"
            :page="options.page"
            :page-count="totalNumberOfPages"
            :items-per-page="options.itemsPerPage"
            :items-per-page-options="itemsPerPageOptions"
            :loading="isTableBusy"
            @update:page="options.page = $event"
            @update:items-per-page="options.itemsPerPage = $event; options.page = 1"
          />
        </template>
        <template v-else-if="enableCustomFooter || $vuetify.display.smAndDown" v-slot:bottom="{page, pageCount}">
          <div class="d-flex justify-end py-4">
            <v-container class="max-width text-center">
              <v-pagination v-if="!isTableBusy"
                v-model="options.page"
                :length="totalNumberOfPages"

                density="compact"
                size="small"
                :total-visible="$vuetify.display.smAndDown ? 1 : 3"
                show-first-last-page
                v-bind="footerProps"
              >
                <template #first="{ onClick, disabled, icon }">
                  <v-btn
                    v-bind="defaultPaginationButtonProps"
                    icon="mdi-chevron-double-left"
                    @click="onClick"
                    :disabled="disabled"
                  />
                </template>
                <template #prev="{ onClick, disabled, icon }">
                  <v-btn
                    v-bind="defaultPaginationButtonProps"
                    :icon="icon"
                    @click="onClick"
                    :disabled="disabled"
                  />
                </template>
                <!-- <template #item>
                  <v-menu>
                    <template #activator="{ props }">
                      <v-btn
                        v-bind="{ ...props, ...defaultPaginationButtonProps }"
                        :icon="options.page"
                        @click="onClick"
                        :disabled="disabled"
                      >
                        {{ options.page }}
                      </v-btn>
                    </template>
                    <v-list
                      class="overflow-y-auto"
                      max-height="200"
                      >
                      <v-list-item v-for="page in availablePages" :key="page" @click="options.page = page">
                        {{ page }}
                      </v-list-item>
                    </v-list>
                  </v-menu>
                </template> -->
                <template #next="{ onClick, disabled, icon }">
                  <v-btn
                    v-bind="defaultPaginationButtonProps"
                    :icon="icon"
                    @click="onClick"
                    :disabled="disabled"
                  />
                </template>
                <template #last="{ onClick, disabled, icon }">
                  <v-btn
                    v-bind="defaultPaginationButtonProps"
                    icon="mdi-chevron-double-right"
                    @click="onClick"
                    :disabled="disabled"
                  />
                </template>
              </v-pagination>
              <v-progress-circular v-else
                width="3"
                size="small"
                indeterminate
              ></v-progress-circular>
            </v-container>
          </div>
        </template>

        <!-- Custom Slots -->
        <template v-for="(context, slotName) in slots" v-slot:[slotName]
          :key="`customSlot-${slotName}`"
          >
          <div>
            <ue-recursive-stuff
              v-for="(configuration, i) in context.elements"
              :key="`tag-0-${i}`"
              :configuration="configuration"
            />
          </div>
        </template>

        <!-- #header actions slot: column visibility (cog) -->
        <template v-slot:header.actions="_obj">
          <v-menu v-if="!(hideHeaders || (hideMobileActions && $vuetify.display.xs))"
            :close-on-content-click="false"
            location="bottom"
          >
            <template v-slot:activator="{ props }">
              <v-btn
                :size="isCardLayout ? 'small' : 'large'"
                variant="plain"
                :color="isCardLayout ? 'grey-darken-3' : 'black'"
                icon="mdi-cog-outline"
                :aria-label="$t('fields.column-visibility')"
                v-bind="props"
              />
            </template>
            <v-card>
              <v-card-title>
                <v-list class="">
                  <template v-for="(item, index) in headersModel" :key="index">
                    <v-checkbox v-if="item.key !== 'actions' && !($vuetify.display.xs && item.noMobile === true)"
                      v-model="headersModel[index].visible"
                      color="primary"
                      class="ml-n2"
                      :disabled="headersModel.filter(h => h.key !== 'actions' && h.visible === true).length < 2 && headersModel[index].visible === true"
                      :label="item.title"
                      hide-details
                      density="comfortable"
                    />
                  </template>
                </v-list>
              </v-card-title>
              <v-card-actions>
                <v-btn
                  color="primary"
                  :text="$t('Save')"
                  variant="tonal"
                  @click="applyHeaders"
                  block
                ></v-btn>
              </v-card-actions>
            </v-card>
          </v-menu>
        </template>

        <!-- #formattable headers -->
        <template v-for="(header, i) in formattableHeaders"
          :key="`formattable-header-${i}`"
          v-slot:[`header.${header.key}`]="headerScope"
        >
          {{ headerScope.column.title }}
          <v-tooltip v-if="header.searchable && !hideSearchField" :text="$t('Search')">
            <template v-slot:activator="{ props }">
              <v-icon
                v-bind="props"
                color="medium-emphasis"
                size="small"
                icon="mdi-table-search"

                @click="$refs.searchField.focus()"
              ></v-icon>
            </template>
          </v-tooltip>
          <v-tooltip v-if="header.removable" :text="$t('Remove Column')">
            <template v-slot:activator="{ props }">
              <v-icon
                v-if="header.removable"
                color="medium-emphasis"
                size="small"
                icon="$close"
                @click="removeHeader(header.key)"
                v-bind="props"
              ></v-icon>
            </template>
          </v-tooltip>
          <v-tooltip
            v-if="header.groupable === true"
            :text="isGroupActiveForKey(header.key) ? $t('Clear grouping') : $t('Group by this column')"
          >
            <template v-slot:activator="{ props: groupToggleProps }">
              <v-icon
                v-bind="groupToggleProps"
                size="small"
                icon="mdi-format-list-group"
                :color="isGroupActiveForKey(header.key) ? 'success' : 'medium-emphasis'"
                @click.stop="toggleGroupByColumn(header.key)"
              />
            </template>
          </v-tooltip>

        </template>

        <template v-if="isDraggableActive" v-slot:header.data-table-drag-handle>
          <v-tooltip :text="$t('fields.medias.reorder', 'Reorder')" location="top">
            <template v-slot:activator="{ props: dragHeaderProps }">
              <v-icon
                v-bind="dragHeaderProps"
                size="small"
                color="medium-emphasis"
                icon="mdi-drag-vertical"
              />
            </template>
          </v-tooltip>
        </template>

        <template v-if="isDraggableActive" v-slot:item.data-table-drag-handle>
          <v-tooltip :text="$t('fields.medias.reorder', 'Reorder')" location="top">
            <template v-slot:activator="{ props: dragHandleProps }">
              <v-icon
                v-bind="dragHandleProps"
                class="drag__handle ue-table__drag-handle"
                size="small"
                color="medium-emphasis"
                icon="mdi-drag-vertical"
              />
            </template>
          </v-tooltip>
        </template>

        <template v-slot:header.data-table-group>
          <div class="d-inline-flex align-center ga-1 flex-nowrap">
            <span>{{ $t('Group') }}</span>
            <v-tooltip
              v-if="isGroupingActive"
              :text="$t('Clear grouping')"
            >
              <template v-slot:activator="{ props: clearGroupProps }">
                <v-icon
                  v-bind="clearGroupProps"
                  size="small"
                  color="medium-emphasis"
                  icon="mdi-ungroup"
                  @click.stop="clearGroupBy"
                />
              </template>
            </v-tooltip>
          </div>
        </template>

        <!-- Full-width group bar: one colspan cell so flex uses horizontal space (replaces default multi-td row) -->
        <template v-slot:group-header="slotProps">
          <TableGroupHeaderRow
            :key="`group-header_${slotProps.item.id}`"
            :group="slotProps.item"
            :columns="slotProps.columns"
            :show-select="$store.getters.isSuperAdmin && showSelect"
            :formatter-column="formatterColumnForGroupKey(slotProps.item.key)"
            :synthetic-item="syntheticItemForGroup(slotProps.item)"
            :handle-formatter="handleFormatter"
            :item-action="itemAction"
            :cell-options="cellOptions"
            :disable-formatter-tooltip="isDataTableMobile"
          />
        </template>

        <!-- Formatter columns: item.<key> on v-data-table-server so VDataTableRows forwards slots to VDataTableRow (custom v-slot:item breaks item.actions). -->
        <template
          v-for="(col, i) in formatterColumns"
          :key="`formatter-${i}`"
          v-slot:[`item.${col.key}`]="slotProps"
        >
          <TableFormatterCell
            :col="col"
            :item="slotProps.item"
            :handle-formatter="handleFormatter"
            :item-action="itemAction"
            :cell-options="cellOptions"
            :clickable-row="isClickableRows"
            :disable-tooltip="isDataTableMobile"
          />
        </template>

        <template v-slot:item.actions="{ item }">
          <template v-if="!( (hideMobileActions && $vuetify.display.xs) || (visibleRowActions.length === 0) )">
            <v-menu v-if="actionShowingType === 'dropdown'"
              :close-on-content-click="false"
              left
              offset-x
              class="action-dropdown"
              >
              <template v-slot:activator="{ props }">
                <v-icon
                  size="large"
                  :color="isCardLayout ? 'grey-darken-3' : 'primary'"
                  :icon="rowActionsIcon"
                  v-bind="props"
                  >
                </v-icon>
              </template>

              <v-list v-for="itemActions in [getItemRowActions(item)]" :key="item.id">
                <template v-for="(action, k) in itemActions" :key="k">
                  <v-divider
                    v-if="action.destructive && k > 0 && !itemActions[k - 1].destructive"
                    class="my-1"
                  />
                  <v-list-item
                    :class="action.class ?? ''"
                    :disabled="isTableBusy"
                    @click="itemAction(item, action)"
                    >
                      <template v-if="action.icon" #prepend>
                        <v-icon size="small" :color="action.menuIconColor ?? action.iconColor" :icon="action.icon" />
                      </template>
                      {{ $t( action.label ) }}
                  </v-list-item>
                </template>
              </v-list>
            </v-menu>

            <div v-else>
              <template v-for="(action, k) in visibleRowActions" :key="k">
                <v-tooltip v-if="itemHasAction(item, action)"
                  :text="$t( action.label )"
                  location="top"
                  :disabled="action.is !== 'v-icon'"
                  :class="action.class ?? ''"
                  >
                  <template v-slot:activator="{ props }">
                    <component :is="action.is"
                      @click="itemAction(item, action)"
                      v-bind="{
                        ...(action.hasTooltip ? props : {}),
                        ...(action.componentProps ?? {}),
                        disabled: isTableBusy || (action.componentProps?.disabled ?? false),
                      }"
                    >
                      <template #prepend>
                        <v-icon small :color="action.iconColor" left :icon="action.icon" />
                      </template>
                      <template v-if="action.is !== 'v-icon'">
                        {{ $t( action.label ) }}
                      </template>
                      <template v-else>
                        {{ action.icon }}
                      </template>
                    </component>
                  </template>
                </v-tooltip>
              </template>
            </div>
          </template>
        </template>

        <!-- MARK: Infinite Scroll Triggering Component -->
        <template v-slot:body.append>
            <v-card v-intersect="onIntersect" v-if="enableInfiniteScroll"/>
            <v-progress-circular :indeterminate="isTableBusy" v-if="enableInfiniteScroll && isTableBusy"></v-progress-circular>
        </template>

        <template v-if="isDraggableActive" v-slot:tbody>
          <Draggable
            v-model="elements"
            item-key="id"
            v-bind="dragOptions"
            tag="tbody"
            class="v-data-table__tbody"
            role="rowgroup"
            @update:modelValue="sortElements"
          >
            <template #item="itemSlot">
              <VDataTableRow
                :index="itemSlot.index"
                :item="draggableItems[itemSlot.index]"
                :mobile="datatable?.mobile ?? isDataTableMobile"
              >
                <template
                  v-for="(_, name) in datatable?.$slots ?? {}"
                  :key="name"
                  v-slot:[name]="slotData"
                >
                  <component
                    :is="datatable.$slots[name]"
                    v-bind="{
                      ...slotData,
                      item: elements[itemSlot.index],
                    }"
                  />
                </template>
              </VDataTableRow>
            </template>
          </Draggable>
        </template>

      </v-data-table-server>
    <div v-if="!isCardLayout" :class="['ue-datatable__container', noFullScreen ? 'd-flex flex-column flex-grow-1 min-height-0' : 'fill-heigh ue-datatable--full-screen' ]">
    </div>
  </v-sheet>
</template>

<script>
import Draggable from 'vuedraggable'
import { VDataTableRows } from 'vuetify/lib/components/VDataTable/index.mjs'
import { VDataTableRow } from 'vuetify/lib/components/VDataTable/index.mjs'
import TableActions from '__components/table/TableActions.vue'

import {
  makeTableProps,
  makeDraggableProps,
  makeFormatterProps,
  useTable,
  useDraggable,
} from '@/hooks'

import {
  makeTableNamesProps,
  makeTableFiltersProps,
  makeTableHeadersProps,
  makeTableFormsProps,
  makeTableItemActionsProps,
  makeTableActionsProps,
  makeTableModalsProps,
} from '@/hooks/table'

import ActiveTableItem from '__components/labs/ActiveTableItem.vue'
import TableFormatterCell from '__components/table/TableFormatterCell.vue'
import TableGroupHeaderRow from '__components/table/TableGroupHeaderRow.vue'
import TablePaginationFooter from '__components/table/TablePaginationFooter.vue'

const { ignoreFormatters } = makeFormatterProps()

export default {
  components: {
    ActiveTableItem,
    Draggable,
    VDataTableRow,
    TableActions,
    TableFormatterCell,
    TableGroupHeaderRow,
    TablePaginationFooter,
  },
  props: {
    ...makeTableNamesProps(),
    ...makeTableFiltersProps(),
    ...makeTableHeadersProps(),
    ...makeTableFormsProps(),
    ...makeTableItemActionsProps(),
    ...makeTableActionsProps(),
    ...makeTableModalsProps(),
    ...makeTableProps(),
    ...makeDraggableProps(),
    ...ignoreFormatters
  },
  setup (props, context) {
    return {
      ...useDraggable(props, context),
      ...useTable(props, context),
    }
  },
  data () {
    return {
      datatable: {},
    }
  },
  mounted () {
    document.documentElement.style.setProperty('--table-header-color', this.headerOptions.color);

    this.$nextTick(() => {
      if (this.$refs.datatable) {
        this.datatable = this.$refs.datatable;
      }
    });

    this.initialize()
  },
  created () {

  },
  methods: {
    formatterColumnForGroupKey (key) {
      return this.formatterColumns.find((c) => c.key === key) ?? null
    },
    syntheticItemForGroup (group) {
      const k = group?.key
      const v = group?.value
      if (!k) {
        return {}
      }
      return { [k]: v, id: group.id ?? `group-${k}` }
    }
  },

}
</script>

<style lang="sass">
  // Fixed width for Vuetify `data-table-group` column (chevron / indent); stable across expand/collapse clicks
  #ue-table.ue-table--has-group-by
    &:not(.ue-table--has-row-select)
      .v-data-table__th:first-child,
      .v-data-table__td:first-child
        width: 100px !important
        min-width: 100px !important
        max-width: 100px !important
    &.ue-table--has-row-select
      .v-data-table__th:nth-child(2),
      .v-data-table__td:nth-child(2)
        width: 100px !important
        min-width: 100px !important
        max-width: 100px !important

  #ue-table.ue-table--draggable
    .ue-table__drag-handle
      cursor: grab
      opacity: 0.45
      transition: opacity 0.15s ease, color 0.15s ease

    tr:hover .ue-table__drag-handle
      opacity: 1
      color: rgb(var(--v-theme-primary)) !important

    .sortable-chosen .ue-table__drag-handle,
    .sortable-drag .ue-table__drag-handle
      cursor: grabbing
      opacity: 1

  #ue-table
    .v-data-table-group-header-row
      > td
        vertical-align: middle
        text-align: start !important

    .ue-table-group-header-td
      padding: 8px 16px

    .ue-table-group-header
      min-height: 40px
      justify-content: flex-start !important

  // Striped tables: do not apply alternating grey to full-width group header row
  #ue-table.ue-datatable--striped
    .v-data-table-group-header-row > td
      background: rgb(var(--v-theme-surface)) !important

  // tableLayout: 'card' - shared list design (toolbar controls, flat rows, white header, pagination footer)
  $ue-table-card-border: thin solid rgba(var(--v-border-color), var(--v-border-opacity))
  $ue-table-card-radius: 12px

  #ue-table.ue-table--card
    --v-table-header-height: 52px
    --v-table-row-height: 60px

    > .v-toolbar
      .v-toolbar__content
        height: auto !important
        align-items: flex-start

      .ue-table__controls,
      .ue-table__controls > .d-flex
        gap: 12px !important

      .ue-table__controls .v-btn:not(.v-btn--icon)
        height: 44px
        text-transform: none

      .ue-table__search
        --v-input-control-height: 44px

    > .ue-table__advanced-filter-row:empty
      display: none !important

    > .v-table__wrapper
      flex: 1 1 0
      min-height: 0
      background: rgb(var(--v-theme-surface))

      > table > thead > tr > th
        background: rgb(var(--v-theme-surface)) !important
        font-size: 0.75rem
        font-weight: 500
        border-bottom: $ue-table-card-border !important

    &.ue-datatable--striped
      > .v-table__wrapper > table > tbody > tr
        > td
          border-bottom: 0 !important

        &:nth-of-type(2n) > td
          background-color: var(--ue-table-stripe-color, rgb(var(--v-theme-grey-lighten-6))) !important

    &.ue-datatable--fixed-last-column
      .v-table__wrapper table
        th, td
          &:last-child
            box-shadow: none
            border-left: $ue-table-card-border

  // titlePlacement: 'outside' - title/toolbar sit on the page, rows + footer form one bordered card
  #ue-table.ue-table--title-outside
    > .ue-table__toolbar--outside
      padding-bottom: 16px

      .v-toolbar__content
        padding: 0

    > .v-table__wrapper
      border: $ue-table-card-border
      border-bottom: 0
      border-radius: $ue-table-card-radius $ue-table-card-radius 0 0

    &:not(:has(> .ue-table__footer)) > .v-table__wrapper
      border-bottom: $ue-table-card-border
      border-radius: $ue-table-card-radius

    > .ue-table__footer
      background: rgb(var(--v-theme-surface))
      border: $ue-table-card-border
      border-radius: 0 0 $ue-table-card-radius $ue-table-card-radius

  // transparentBody: rows sit directly on the page (e.g. a custom row rendering its own cards)
  #ue-table.ue-table--transparent-body
    background: transparent

    > .v-table__wrapper,
    > .ue-table__footer
      background: transparent !important
      border: 0 !important
      border-radius: 0 !important

  // titlePlacement: 'inside' on the card layout - the sheet is the card; title, rows and footer share it
  #ue-table.ue-table--card-inside
    > .ue-table__toolbar--card
      border-bottom: $ue-table-card-border

      .v-toolbar__content
        padding: 16px

    > .v-table__wrapper
      min-height: calc(var(--v-table-header-height) + 3 * var(--v-table-row-height))

      > table > thead > tr > th
        text-transform: uppercase

  // Inline controls (titlePlacement top, lg+): the title keeps its content width and the controls take
  // the rest of the row. Overflowing controls wrap to a lower line inside their own box instead of
  // spilling left over the title (justify-end would otherwise push the overflow under the title).
  .ue-table__controls--inline
    flex: 1 1 0
    min-width: 0
    flex-wrap: wrap

    // Action wrapper is flattened so its buttons become items of the same wrap line (not one block).
    > .ue-table__actions
      display: contents

  .ue-datatable__container
    width: 100%

    &.d-flex
      flex: 1 1 auto
      min-height: 0

    // &.ue-datatable--full-screen
    //   height: calc(100vh - (2*8 * $spacer))

  .v-table
    &.ue-datatable
      &--bottom-controls
        .v-toolbar__content
          display: block
          height: unset !important

      &--no-border-row
        .v-table__wrapper
          > table
            > tbody
              > tr:not(:last-child)
                > td,
                > th
                  border: none!important

      &--rounded-row
        th
          background: rgb(var(--v-theme-grey-lighten-5)) !important //TODO: table action border must be variable
        tr
          // &:first-child
          td,th
            &:first-child
              border-bottom-left-radius: 8px
              border-top-left-radius: 8px

            &:last-child
              border-bottom-right-radius: 8px
              border-top-right-radius: 8px

      &--striped
        tr
          &:nth-of-type(2n)
            td
              background-color: rgb(var(--v-theme-grey-lighten-6)) !important //TODO: table action border must be variable


    .action-dropdown
      .v-overlay__content
        border: 1px solid #49454F !important //TODO: table action border must be variable

    &.ue-datatable--fixed-last-column
      .v-table__wrapper
        table
          th, td
            &:last-child
              position: sticky !important
              right: 0
              background-color: rgb(var(--v-theme-surface))
              box-shadow: -1px 0 4px -2px rgba(0, 0, 0, 0.15)
</style>
