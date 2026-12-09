// @vitest-environment happy-dom
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('vue-router', () => ({ useRoute: () => ({ params: { formId: 'f1' }, query: { token: 't' } }) }))
vi.mock('@tma/api/tmaApi', () => ({ fetchFormDefinition: vi.fn(), submitForm: vi.fn() }))

import { fetchFormDefinition, submitForm } from '@tma/api/tmaApi'
import FormView from './FormView.vue'

const fetchMock = vi.mocked(fetchFormDefinition)
const submitMock = vi.mocked(submitForm)

beforeEach(() => {
    fetchMock.mockReset()
    submitMock.mockReset()
    window.Telegram = {
        WebApp: {
            ready: vi.fn(), expand: vi.fn(), close: vi.fn(), showAlert: vi.fn(),
            initData: '', initDataUnsafe: { user: { language_code: 'ru' } }, colorScheme: 'light', themeParams: {},
            MainButton: { setText: vi.fn(), show: vi.fn(), hide: vi.fn(), onClick: vi.fn(), offClick: vi.fn() },
        },
    }
})

describe('the Mini App form screen without any server texts', () => {
    it('is an alert whose retry button has an accessible name in the user language', async () => {
        fetchMock.mockRejectedValue(Object.assign(new Error('offline'), { status: 0 }))
        const wrapper = mount(FormView)

        await flushPromises()

        expect(wrapper.find('[role="alert"]').exists()).toBe(true)
        expect(wrapper.find('button').attributes('aria-label')).toBe('Повторить')
    })

    it('says to reopen the form after a refused sign-in, with no retry button', async () => {
        fetchMock.mockRejectedValue(Object.assign(new Error('401'), { status: 401 }))
        const wrapper = mount(FormView)

        await flushPromises()

        expect(wrapper.find('[role="alert"]').text()).toBe('Откройте форму заново из чата')
        expect(wrapper.find('button').exists()).toBe(false)
    })

    it('says to wait after a throttle and keeps the retry button', async () => {
        fetchMock.mockRejectedValue(Object.assign(new Error('429'), { status: 429 }))
        const wrapper = mount(FormView)

        await flushPromises()

        expect(wrapper.text()).toContain('Слишком много попыток, попробуйте через минуту')
        expect(wrapper.find('button').attributes('aria-label')).toBe('Повторить')
    })
})

describe('the Mini App form screen after the main button sends the answers', () => {
    const definition = {
        id: 'f1',
        language: 'ru',
        fields: [{ id: 'a', type: 'text', label: 'Имя', required: false }],
        title: 'Анкета',
        texts: { submit: 'Отправить', error: 'Ошибка', closed_title: 'Форма закрыта', closed_body: 'Эта форма больше не принимает ответы.' },
    }

    async function openAndPress() {
        fetchMock.mockResolvedValue(definition)
        const wrapper = mount(FormView)

        await flushPromises()

        const mainButton = window.Telegram!.WebApp.MainButton
        const onClick = vi.mocked(mainButton.onClick).mock.calls[0][0] as () => Promise<void>

        await onClick()
        await flushPromises()

        return { wrapper, mainButton }
    }

    it('replaces the form by the reopen notice and hides the main button on a refused sign-in', async () => {
        submitMock.mockRejectedValue(Object.assign(new Error('401'), { status: 401 }))

        const { wrapper, mainButton } = await openAndPress()

        expect(mainButton.hide).toHaveBeenCalledTimes(2)
        expect(wrapper.find('form, input').exists()).toBe(false)
        expect(wrapper.find('[role="alert"]').text()).toBe('Откройте форму заново из чата')
    })

    it('replaces the form by the closed page and keeps the Mini App open when the submission is refused as closed', async () => {
        submitMock.mockRejectedValue(Object.assign(new Error('409'), { status: 409, body: {} }))

        const { wrapper, mainButton } = await openAndPress()

        expect(mainButton.hide).toHaveBeenCalled()
        expect(window.Telegram!.WebApp.close).not.toHaveBeenCalled()
        expect(wrapper.find('form, input').exists()).toBe(false)
        expect(wrapper.text()).toContain('Форма закрыта')
    })

    it('names the form for assistive technology', async () => {
        fetchMock.mockResolvedValue(definition)
        const wrapper = mount(FormView)

        await flushPromises()

        expect(wrapper.find('[role="group"]').attributes('aria-label')).toBe('Анкета')
    })

    it('keeps the form and the main button and shows the throttle notice on a 429', async () => {
        submitMock.mockRejectedValue(Object.assign(new Error('429'), { status: 429 }))

        const { wrapper, mainButton } = await openAndPress()

        expect(mainButton.hide).toHaveBeenCalledTimes(1)
        expect(wrapper.find('input').exists()).toBe(true)
        expect(wrapper.find('[role="alert"]').text()).toBe('Слишком много попыток, попробуйте через минуту')
    })
})
