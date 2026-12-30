<script setup>
  import { ref, computed, onMounted, watch, useAttrs } from 'vue'
  import { useI18n } from 'vue-i18n'
  import {
    useInput,
    makeInputProps,
    makeInputEmits,
    useValidation,
    useDynamicModal,
    useAuthorization,
    useAlert
  } from '@/hooks'
  import axios from 'axios'

  const props = defineProps({
    ...makeInputProps(),
    name: {
      type: String,
      default: 'date',
    },
    variant: {
      type: String,
      default: 'outlined',
    },
    density: {
      type: String,
      default: 'default',
    },
    useTimezone: {
      type: Boolean,
      default: false,
    },
  })

  const emit = defineEmits([...makeInputEmits])

  const findActiveTimezone = () => {
    const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone
    return timezone
  }

  const substractTimezone = (date) => {
    if (!date || date === 'null' || date === '') return null

    const timezone = findActiveTimezone()
    const newDate = new Date(date)

    // Check if date is valid
    if (isNaN(newDate.getTime())) return null

    const timezoneOffset = newDate.getTimezoneOffset()
    const substractedDate = new Date(newDate.getTime() - timezoneOffset * 60000)
    return substractedDate
  }

  const addTimezone = (date) => {
    if (!date || date === 'null' || date === '') return null

    const timezone = findActiveTimezone()
    const newDate = new Date(date)

    // Check if date is valid
    if (isNaN(newDate.getTime())) return null

    const timezoneOffset = newDate.getTimezoneOffset()
    const addedDate = new Date(newDate.getTime() + timezoneOffset * 60000)
    return addedDate
  }

  const { input, id , boundProps } = useInput(props, {
    emit,
    initializeInput: (val) => {
      if (!val) return null

      if (!props.useTimezone) {
        return addTimezone(val)
      }
      return val
    },
    updateModelValue: (val, old) => {
      if (!val) {
        emit('update:modelValue', null)
        return
      }

      if (!props.useTimezone) {
        const adjustedDate = substractTimezone(val)
        emit('update:modelValue', adjustedDate)
      } else {
        emit('update:modelValue', val)
      }
    }
  })

  // `min` / `max` accept the keyword 'today', resolved to the browser's local date.
  // A date computed on the server is in the server's timezone and can block (or allow)
  // the wrong day for viewers in other timezones.
  const attrs = useAttrs()

  const localToday = () => {
    const now = new Date()
    const pad = (n) => String(n).padStart(2, '0')
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`
  }

  const resolveDateKeyword = (value) => value === 'today' ? localToday() : value

  const pickerAttrs = computed(() => {
    const resolved = { ...attrs }
    if (resolved.min !== undefined) resolved.min = resolveDateKeyword(resolved.min)
    if (resolved.max !== undefined) resolved.max = resolveDateKeyword(resolved.max)
    return resolved
  })

  const {requiredRule, minRule, futureDateRule, dateRule, invokeRule} = useValidation(props)
  const { t, d } = useI18n()
  const DynamicModal = useDynamicModal()
  const Authorization = useAuthorization()
  const Alert = useAlert()
</script>

<template>
  <v-input
    v-model="input"
    class="v-input-date"
    :rules="$attrs.rules"
    >
    <template v-slot:default="defaultSlot">
      <v-date-input
        v-model="input"
        :density="density"
        :label="label"
        :variant="variant"
        v-bind="pickerAttrs"
        :rules="[]"
        :error="defaultSlot.isValid?.value === false"
        hide-details
      />
    </template>
  </v-input>
</template>

<style lang="scss">

</style>
