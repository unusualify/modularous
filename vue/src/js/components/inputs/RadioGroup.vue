<template>
  <v-radio-group v-model="input" direction="horizontal"  class="v-input-radio-group" hide-details>
    <ue-title v-if="label" :text="label" color="grey-darken-5" padding="b-4" margin="b-0" transform="none"/>
    <v-row
      :class="[
        $vuetify.display.mdAndUp && isCentered ? 'me-auto ms-auto' : '',
      ]"
      :style="{
        ...(!$vuetify.display.mobile ? {maxWidth: maxWidth, minWidth: minWidth} : {}),
      }">
      <v-col v-for="(item, i) in items" :key="`col-${item[itemValue]}`" :cols="12" :md="6">
        <v-sheet
          v-if="isCardVariant"
          v-ripple
          :class="[
            'v-input-radio-group__card h-100',
            {
              'v-input-radio-group__card--tonal': variant === 'tonal',
              'v-input-radio-group__card--selected': input == item[itemValue],
            },
          ]"
          :color="input == item[itemValue] && variant === 'card' ? color : 'surface'"
          role="button"
          @click="($attrs.disabled || protectInitialValue) ? null : input = item[itemValue]"
        >
          <v-radio
            :value="item[itemValue]"
            :color="input == item[itemValue] && variant === 'card' ? 'white' : color"
            :disabled="$attrs.disabled ?? false"
            density="compact"
            class="flex-grow-0"
          />
          <div>
            <div class="v-input-radio-group__card-title">{{ item[itemTitle] }}</div>
            <div v-if="item[descriptionTitle]"
              class="v-input-radio-group__card-description"
              v-html="item[descriptionTitle]"
            />
          </div>
        </v-sheet>
        <v-btn
          v-else
          block
          class="v-input-radio-group__btn"
          :color="color"
          :variant="input == item[itemValue] ? 'elevated' : 'outlined'"
          :disabled="$attrs.disabled ?? false"
          :readonly="protectInitialValue"
          @click="input=item[itemValue]"
        >
          <template #prepend>
            <v-radio :value="item[itemValue]" :disabled="$attrs.disabled ?? false"></v-radio>
          </template>
          {{ item[itemTitle] }}
        </v-btn>

        <div v-if="!isCardVariant && item[descriptionTitle]" class="text-body-small pa-2" v-html="item[descriptionTitle]"></div>
      </v-col>
    </v-row>
  </v-radio-group>
</template>

<script setup>
import { computed } from 'vue'
import { useInput, makeInputProps, makeInputEmits } from '@/hooks'

const props = defineProps({
  ...makeInputProps(),
  items: {
    type: Object,
    default: () => []
  },
  itemTitle: {
    type: String,
    default: 'name'
  },
  itemValue: {
    type: String,
    default: 'id'
  },
  descriptionTitle: {
    type: String,
    default: 'description'
  },
  color: {
    type: String,
    default: 'primary'
  },
  maxWidth: {
    type: [String, Number],
    default: null
  },
  minWidth: {
    type: [String, Number],
    default: null
  },
  isCentered: {
    type: Boolean,
    default: false
  },
  variant: {
    type: String,
    default: 'button',
    validator: (value) => ['button', 'card', 'tonal'].includes(value)
  }
})

const emit = defineEmits([...makeInputEmits])

const isCardVariant = computed(() => ['card', 'tonal'].includes(props.variant))

const initializeInput = (val) => {
  return val
}

const { input } = useInput(props, {
  ...{
    emit
  },
  ...{ initializeInput }
})

</script>

<style lang="sass">
  .v-input-radio-group
    .v-input__control
      display: block


    .v-input-radio-group__btn
      padding-left: 4px
      justify-content: flex-start !important

      .v-btn__content
        width: 100%
        white-space: normal

    .v-input-radio-group__card
      display: flex
      align-items: flex-start
      gap: 16px
      min-height: 92px
      padding: 24px
      border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity))
      border-radius: 12px
      cursor: pointer

      .v-input-radio-group__card-title
        font-size: 14px
        font-weight: 500
        line-height: 24px
        // CSS uppercase honours the document `lang` (e.g. Turkish i → İ); JS toUpperCase() does not.
        text-transform: uppercase
        color: rgb(var(--v-theme-primary))

      .v-input-radio-group__card-description
        margin-top: 4px
        font-size: 12px
        line-height: 18px
        color: rgb(var(--v-theme-primary-darken-3))

      &--selected
        border-color: transparent

        .v-input-radio-group__card-title,
        .v-input-radio-group__card-description
          color: rgb(var(--v-theme-on-primary))

      &--tonal
        align-items: center
        gap: 12px
        min-height: 0
        padding: 10px 16px
        border-radius: 8px

        .v-input-radio-group__card-title
          font-weight: 600

        &.v-input-radio-group__card--selected
          background: rgba(var(--v-theme-primary), 0.08) !important
          border-color: rgb(var(--v-theme-primary))

          .v-input-radio-group__card-title
            color: rgb(var(--v-theme-primary-darken-3))


</style>

<style lang="scss">

</style>
