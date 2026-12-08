// utils/formEventFormatters/formatToggleInput.js
import formatHelpers from './helpers'
import _ from 'lodash-es'

import store from '@/store'  // Adjust path to your store file
import { CACHE } from '@/store/mutations'

// args: target, value path, level, scope
//   scope 'rules' → only rawRules is toggled; d-none is left to other toggles
export default async function formatToggleInput(args, model, schema, input, index = null, preview = []) {
  const inputNotation = formatHelpers.getInputToFormat(args, model, schema, index )

  if(!inputNotation)
    return

  const inputToFormat = inputNotation // 1.
  const setPropFormat = args.shift() ?? 'items.*.toggleValue' // 2.
  let toggleLevel = args.shift() ?? '-1' // 3.
  const toggleScope = args.shift() ?? 'all' // 4.

  toggleLevel = parseInt(toggleLevel) ?? -1

  let {handlerName, handlerSchema, handlerValue} = formatHelpers.handlers(input, model, index)

  if(handlerValue === undefined || handlerValue === null){
    return
  }

  let newValue = formatHelpers.getNewValue(setPropFormat, handlerValue, handlerSchema)

  if(newValue !== undefined && newValue !== null && _.isBoolean(newValue)){
    let activate = newValue

    const targetInput = __data_get(schema, inputNotation)

    let selfCacheMainKey = `formatToggleInput:${inputNotation}`

    handleToggleInput(activate, inputNotation, targetInput, schema, selfCacheMainKey, toggleLevel, 0, toggleScope)
  }
}

const isEmptyRule = (rule) => rule === undefined || rule === null || rule === ''

const isHidden = (schema, notation) => {
  const classes = _.get(schema, `${notation}.class`)

  return typeof classes === 'string' && classes.split(' ').includes('d-none')
}

// One saved rule per input. A shared key per toggle origin made sibling inputs
// restore each other's rules (e.g. the Spanish upload getting press_release_images' rule).
const savedRuleKey = (cacheParent, toggleSetterNotation) => `${cacheParent}|${toggleSetterNotation}|rawRules`

const handleToggleInput = (isActivate, toggleSetterNotation, input, schema, cacheParent, level = -1, count = 0, scope = 'all') => {
  count += 1

  const rulesOnly = scope === 'rules'

  // Visibility: activation removes d-none, deactivation adds it
  if(!rulesOnly){
    const classNotation = `${toggleSetterNotation}.class`
    const currentClasses = _.get(schema, classNotation)
    let classes = currentClasses ? currentClasses.split(' ') : []

    if(isActivate){
      classes = classes.filter(cls => cls !== 'd-none')
    }else{
      classes.push('d-none')
      classes = _.uniq(classes)
    }
    _.set(schema, classNotation, classes.join(' '))
  }

  // Rules: a deactivated input must not validate; its rule is saved so it can come back unchanged
  const rawRulesNotation = `${toggleSetterNotation}.rawRules`
  const savedKey = savedRuleKey(cacheParent, toggleSetterNotation)
  const currentRule = _.get(schema, rawRulesNotation)

  if(isActivate){
    // A hidden input (d-none) keeps its rules cleared, with its whole subtree
    if(rulesOnly && isHidden(schema, toggleSetterNotation)){
      return
    }

    // Only restore an input that is currently empty, so a rule set by another event is never overwritten
    if(isEmptyRule(currentRule)){
      const saved = store.getters[CACHE.GET_CACHE](savedKey)
      const restored = !isEmptyRule(saved) ? saved : _.get(schema, `${toggleSetterNotation}._cached-rawRules`)

      if(!isEmptyRule(restored)){
        _.set(schema, rawRulesNotation, restored)
      }
    }
  }else{
    // Save only a real rule; saving '' would wipe the rule saved by an earlier deactivation
    if(!isEmptyRule(currentRule)){
      store.commit(CACHE.PUT_CACHE, { key: savedKey, value: currentRule })
    }
    _.set(schema, rawRulesNotation, '')
  }

  if(level > -1 && level <= count){
    return
  }

  if(input.schema && _.isObject(input.schema)){
    _.each(input.schema, (subInput, subInputName) => {
      handleToggleInput(isActivate, `${toggleSetterNotation}.schema.${subInputName}`, subInput, schema, cacheParent, level, count, scope)
    })
  }
}
