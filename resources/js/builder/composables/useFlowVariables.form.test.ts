import {beforeEach, describe, expect, it, vi} from 'vitest'
import {createPinia, setActivePinia} from 'pinia'

vi.mock('@inertiajs/vue3', () => ({usePage: () => ({props: {translations: {builder: {}}}})}))
vi.mock('@builder/api/builderApi', () => ({fetchNodeTypes: vi.fn()}))

import {useBuilderStore} from '@builder/store/builderStore'
import {useFlowVariables} from './useFlowVariables'

function initWith(config: Record<string, unknown>) {
    const store = useBuilderStore()
    store.init({
        flowId: 'f1', name: 'F', draftVersion: 1,
        definition: {
            nodes: [
                {id: 'form', type: 'form', version: 1, config},
                {id: 'e', type: 'end', version: 1, config: {}},
            ],
            edges: [],
        },
    } as never)
}

describe('variable picker and a form node', () => {
    beforeEach(() => setActivePinia(createPinia()))

    it('offers the variable the answers are saved to as a session variable', () => {
        initWith({save_to: {name: 'signup', storage: 'session', type: 'json', group: null}})

        const found = useFlowVariables().userVars.value.find((v) => v.path === 'flow.signup')

        expect(found).toBeDefined()
        expect(found?.source.kind).toBe('temporary')
        expect(found?.sourceNodeId).toBe('form')
    })

    it('offers nothing while no variable is set', () => {
        initWith({form_id: 'x'})

        expect(useFlowVariables().userVars.value.map((v) => v.path)).not.toContain('flow.signup')
    })
})
