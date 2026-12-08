import { describe, it, expect, vi, beforeAll } from 'vitest'

// Real cache module behind a minimal store, so formatToggleInput / formatSet run their genuine cache logic
vi.mock('@/store', async () => {
  const cache = (await import('@/store/modules/cache.js')).default
  const state = {}
  const getters = {}
  for (const [name, getter] of Object.entries(cache.getters)) {
    getters[name] = getter(state)
  }
  return {
    default: {
      getters,
      commit: (type, payload) => cache.mutations[type](state, payload),
    },
  }
})

let formatToggleInput
let formatSet

beforeAll(async () => {
  const helpers = await import('@/utils/helpers')
  window.__data_get = helpers.dataGet
  window.__wildcard_change = helpers.wildcardChange
  window.__isset = helpers.isset
  window.__extractForeignKey = helpers.extractForeignKey
  formatToggleInput = (await import('@/utils/formEventFormatters/formatToggleInput.js')).default
  formatSet = (await import('@/utils/formEventFormatters/formatSet.js')).default
})

// Mirrors the trait: schema[2] is form 3, the content group sits at schema[2].content
function makeContentForm (contentSchema) {
  return [{}, {}, { content: { type: 'group', name: 'content', schema: contentSchema } }]
}

const CONTENT_TYPE_SOURCE = {
  name: 'content-type',
  parentName: 'content',
  items: [
    { id: 1, 'wrap-media-content_toggleInputValue': true, 'wrap-brief-content_toggleInputValue': false },
    { id: 2, 'wrap-media-content_toggleInputValue': false, 'wrap-brief-content_toggleInputValue': true },
  ],
}

async function toggleMedia (schema, model, contentType) {
  model[0].content['content-type'] = contentType
  await formatToggleInput(
    ['3.content.schema.wrap-media-content', 'items.*.wrap-media-content_toggleInputValue', '2'],
    model, schema, CONTENT_TYPE_SOURCE, 0,
  )
}

const mediaChildren = (schema) => schema[2].content.schema['wrap-media-content'].schema

describe('press release rule toggling', () => {
  it('re-activating the media wrapper restores each child\'s OWN rule, not a sibling\'s', async () => {
    const schema = makeContentForm({
      'wrap-media-content': {
        schema: {
          press_release_images: { name: 'press_release_images', rules: 'sometimes|required', rawRules: 'sometimes|required' },
          '1_content': { name: 'content.1_content', rules: 'required:array:1', rawRules: 'required:array:1' },
        },
      },
    })
    const model = [{ content: { 'content-type': 1 } }]

    await toggleMedia(schema, model, 2)
    expect(mediaChildren(schema)['1_content'].rawRules).toBe('')
    expect(mediaChildren(schema).press_release_images.rawRules).toBe('')

    await toggleMedia(schema, model, 1)
    expect(mediaChildren(schema).press_release_images.rawRules).toBe('sometimes|required')
    expect(mediaChildren(schema)['1_content'].rawRules).toBe('required:array:1')
  })

  it('repeated deactivation does not wipe the saved rule', async () => {
    const schema = makeContentForm({
      'wrap-media-content': {
        schema: {
          '1_content': { name: 'content.1_content', rules: 'required:array:1', rawRules: 'required:array:1' },
        },
      },
    })
    const model = [{ content: { 'content-type': 1 } }]

    await toggleMedia(schema, model, 2)
    await toggleMedia(schema, model, 2)
    await toggleMedia(schema, model, 1)

    expect(mediaChildren(schema)['1_content'].rawRules).toBe('required:array:1')
  })

  it('an input whose rule was changed while active keeps that rule on re-activation', async () => {
    const schema = makeContentForm({
      'wrap-media-content': {
        schema: {
          '1_content': { name: 'content.1_content', rules: 'required:array:1', rawRules: 'required:array:1' },
        },
      },
    })
    const model = [{ content: { 'content-type': 1 } }]

    await toggleMedia(schema, model, 1) // already active: must not overwrite
    mediaChildren(schema)['1_content'].rawRules = 'required:array:0'
    await toggleMedia(schema, model, 1)

    expect(mediaChildren(schema)['1_content'].rawRules).toBe('required:array:0')
  })

})

describe('brief subtree when switching content type', () => {
  const briefSchema = (briefType) => makeContentForm({
    'wrap-brief-content': {
      class: '',
      schema: {
        'wrap-brief-content-file': {
          class: briefType === 'upload' ? '' : 'd-none',
          schema: {
            brief_file: { name: 'brief_file', rules: '', rawRules: '', '_cached-rawRules': 'required:array:1' },
          },
        },
        'wrap-brief-content-fields': {
          class: briefType === 'fill' ? '' : 'd-none',
          schema: {
            brand: { name: 'brand', rules: '', rawRules: '', '_cached-rawRules': ['required', 'max:1000'] },
          },
        },
      },
    },
  })

  // Same two ext entries the trait emits for content-type: wrapper visibility, then rules-only subtree
  async function switchContentType (schema, model, contentType) {
    model[0].content['content-type'] = contentType
    await formatToggleInput(
      ['3.content.schema.wrap-brief-content', 'items.*.wrap-brief-content_toggleInputValue', '1'],
      model, schema, CONTENT_TYPE_SOURCE, 0,
    )
    await formatToggleInput(
      ['3.content.schema.wrap-brief-content', 'items.*.wrap-brief-content_toggleInputValue', '-1', 'rules'],
      model, schema, CONTENT_TYPE_SOURCE, 0,
    )
  }

  const brief = (schema, child) => schema[2].content.schema['wrap-brief-content'].schema[child]
  const brandOf = (schema) => brief(schema, 'wrap-brief-content-fields').schema.brand
  const fileOf = (schema) => brief(schema, 'wrap-brief-content-file').schema.brief_file

  it('press release hides the fill-brief fields and clears their rules; create restores them', async () => {
    const schema = briefSchema('fill')
    const model = [{ content: { 'content-type': 2 } }]

    await switchContentType(schema, model, 2) // create + fill brief is active
    expect(brandOf(schema).rawRules).toEqual(['required', 'max:1000'])

    await switchContentType(schema, model, 1) // press release
    expect(brandOf(schema).rawRules).toBe('')

    await switchContentType(schema, model, 2) // back to create
    expect(brandOf(schema).rawRules).toEqual(['required', 'max:1000'])
  })

  it('returning to create with upload selected does not revive the hidden fill-brief rules', async () => {
    const schema = briefSchema('upload')
    const model = [{ content: { 'content-type': 2 } }]

    await switchContentType(schema, model, 2)
    expect(fileOf(schema).rawRules).toBe('required:array:1')
    expect(brandOf(schema).rawRules).toBe('')

    await switchContentType(schema, model, 1)
    expect(fileOf(schema).rawRules).toBe('')
    expect(brandOf(schema).rawRules).toBe('')

    await switchContentType(schema, model, 2)
    expect(fileOf(schema).rawRules).toBe('required:array:1')
    expect(brandOf(schema).rawRules).toBe('')
  })

  it('press release at start: brief rules stay cleared', async () => {
    const schema = briefSchema('upload')
    const model = [{ content: { 'content-type': 1 } }]

    await switchContentType(schema, model, 1)
    expect(fileOf(schema).rawRules).toBe('')
    expect(brandOf(schema).rawRules).toBe('')
  })
})

describe('translate checkbox and Spanish upload rules', () => {
  const approvalCheckbox = () => ({
    type: 'checkbox',
    name: '1_content_translation_approval',
    parentName: 'content',
    ext: [
      ['set', '3.content.schema.wrap-media-content.schema.1_content', 'rawRules', 'min_content.*.value'],
    ],
    min_content: [
      { id: 'false', value: 'required:array:1' },
      { id: 'true', value: 'required:array:0' },
    ],
  })

  const spanishUpload = () => ({
    type: 'filepond',
    name: '1_content',
    parentName: 'content',
    accordingToEmptiness: true,
    rules: 'required:array:1',
    rawRules: 'required:array:1',
    ext: [
      ['set', '3.content.schema.wrap-media-content.schema.1_content', 'rawRules', 'translation_rules.*.value'],
    ],
    translation_rules: [
      { id: 0, value: 'required:array:0' },
      { id: 1, value: 'required:array:1' },
    ],
  })

  const buildSchema = () => {
    const schema = makeContentForm({
      'wrap-media-content': {
        schema: { '1_content': spanishUpload() },
      },
    })
    schema[2].content.schema['wrap-media-content'].schema['1_content_translation_approval'] = approvalCheckbox()
    return schema
  }

  it('checking "translate it for me" makes the Spanish upload optional', async () => {
    const schema = buildSchema()
    const model = [{ content: { '1_content': [], '1_content_translation_approval': true } }]

    await formatSet(
      ['3.content.schema.wrap-media-content.schema.1_content', 'rawRules', 'min_content.*.value'],
      model, schema, schema[2].content.schema['wrap-media-content'].schema['1_content_translation_approval'], 0,
    )

    expect(mediaChildren(schema)['1_content'].rawRules).toBe('required:array:0')
  })

  it('unchecking "translate it for me" makes the Spanish upload required again', async () => {
    const schema = buildSchema()
    const model = [{ content: { '1_content': [], '1_content_translation_approval': false } }]

    await formatSet(
      ['3.content.schema.wrap-media-content.schema.1_content', 'rawRules', 'min_content.*.value'],
      model, schema, schema[2].content.schema['wrap-media-content'].schema['1_content_translation_approval'], 0,
    )

    expect(mediaChildren(schema)['1_content'].rawRules).toBe('required:array:1')
  })

  it('an empty upload (auto-checked translate) is not required, without any checkbox event', async () => {
    const schema = buildSchema()
    const model = [{ content: { '1_content': [] } }]

    await formatSet(
      ['3.content.schema.wrap-media-content.schema.1_content', 'rawRules', 'translation_rules.*.value'],
      model, schema, schema[2].content.schema['wrap-media-content'].schema['1_content'], 0,
    )

    expect(mediaChildren(schema)['1_content'].rawRules).toBe('required:array:0')
  })

  it('an uploaded Spanish file keeps the upload rule', async () => {
    const schema = buildSchema()
    const model = [{ content: { '1_content': [{ id: 'file-1' }] } }]

    await formatSet(
      ['3.content.schema.wrap-media-content.schema.1_content', 'rawRules', 'translation_rules.*.value'],
      model, schema, schema[2].content.schema['wrap-media-content'].schema['1_content'], 0,
    )

    expect(mediaChildren(schema)['1_content'].rawRules).toBe('required:array:1')
  })
})

// Shape of SystemPayment PaymentService `type` radio: numeric ids, boolean toggle values, no scope arg
describe('existing toggleInput consumer (PaymentService transfer_details shape)', () => {
  const PAYMENT_SOURCE = {
    name: 'type',
    items: [
      { id: 1, transfer_details_toggleInputValue: false },
      { id: 2, transfer_details_toggleInputValue: true },
    ],
  }

  const build = () => makeContentForm({
    transfer_details: {
      class: 'd-none',
      schema: {
        iban: { name: 'iban', rules: 'required', rawRules: 'required', '_cached-rawRules': 'required' },
        bank: { name: 'bank', rules: 'required', rawRules: 'required' },
      },
    },
  })

  const toggle = (schema, model, typeId) => {
    model[0].type = typeId
    return formatToggleInput(
      ['3.content.schema.transfer_details', 'items.*.transfer_details_toggleInputValue', '-1'],
      model, schema, PAYMENT_SOURCE, 0,
    )
  }

  it('transfer → standard → transfer keeps each field rule and visibility', async () => {
    const schema = build()
    const model = [{ type: 2 }]
    const details = () => schema[2].content.schema.transfer_details

    await toggle(schema, model, 2)
    expect(details().class).toBe('')
    expect(details().schema.iban.rawRules).toBe('required')

    await toggle(schema, model, 1)
    expect(details().class).toContain('d-none')
    expect(details().schema.iban.rawRules).toBe('')
    expect(details().schema.bank.rawRules).toBe('')

    await toggle(schema, model, 2)
    expect(details().class).toBe('')
    expect(details().schema.iban.rawRules).toBe('required')
    expect(details().schema.bank.rawRules).toBe('required')
  })
})
