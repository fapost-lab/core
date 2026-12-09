import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@tma/api/tmaApi', () => ({
    fetchFormDefinition: vi.fn(),
    submitForm: vi.fn(),
}))

import { fetchFormDefinition, submitForm } from '@tma/api/tmaApi'
import { useForm } from './useForm'

const fetchMock = vi.mocked(fetchFormDefinition)
const submitMock = vi.mocked(submitForm)

const texts = { submit: 'Отправить', fix_answers: 'Исправьте ответы:', busy: 'Занято', error: 'Ошибка', closed_title: 'Закрыто' }

const definition = {
    id: 'f1',
    language: 'ru',
    fields: [{ id: 'a', type: 'text', label: 'Имя', required: true }],
    texts,
}

function refusal(status: number, body: Record<string, unknown> = {}) {
    return Object.assign(new Error('refused'), { status, body })
}

beforeEach(() => {
    fetchMock.mockReset()
    submitMock.mockReset()
})

describe('the Mini App form state', () => {
    it('takes its texts from the form the server sends', async () => {
        fetchMock.mockResolvedValue(definition)
        const form = useForm('f1', 't')

        expect(form.loading.value).toBe(true)
        await form.load()

        expect(form.loading.value).toBe(false)
        expect(form.text('submit')).toBe('Отправить')
        expect(form.answers.value).toEqual({ a: '' })
        expect(form.isValid.value).toBe(false)
    })

    it('asks for the form even without a token and shows the incomplete-link texts of the 422', async () => {
        fetchMock.mockRejectedValue(refusal(422, { texts: { incomplete_body: 'Откройте ещё раз' } }))
        const form = useForm('f1', null)

        await form.load()

        expect(fetchMock).toHaveBeenCalledWith('f1', null)
        expect(form.closedReason.value).toBe('incomplete')
        expect(form.text('incomplete_body')).toBe('Откройте ещё раз')
        expect(form.unavailable.value).toBe(false)
    })

    it.each([
        [403, 'forbidden'],
        [404, 'not_found'],
        [409, 'closed'],
        [410, 'expired'],
    ])('names the reason of a %i refusal that carries texts', async (status, reason) => {
        fetchMock.mockRejectedValue(refusal(status, { texts }))
        const form = useForm('f1', 't')

        await form.load()

        expect(form.closedReason.value).toBe(reason)
    })

    it('shows the wordless unavailable state when the answer has no texts or none came', async () => {
        const form = useForm('f1', 't')

        fetchMock.mockRejectedValueOnce(refusal(0))
        await form.load()
        expect(form.unavailable.value).toBe(true)

        fetchMock.mockRejectedValueOnce(refusal(429))
        await form.load()
        expect(form.unavailable.value).toBe(true)
        expect(form.closedReason.value).toBeNull()

        fetchMock.mockResolvedValueOnce(definition)
        await form.load()
        expect(form.unavailable.value).toBe(false)
    })

    it('keeps the form and the loaded texts on a 422, a 503 and an unknown failure of a submission', async () => {
        fetchMock.mockResolvedValue(definition)
        const form = useForm('f1', 't')

        await form.load()

        submitMock.mockRejectedValueOnce(refusal(422, { errors: { a: ['Заполните'] } }))
        await form.submit()
        expect(form.submitFailure.value).toBe('fix_answers')
        expect(form.fieldErrors.value).toEqual({ a: ['Заполните'] })
        expect(form.text('fix_answers')).toBe('Исправьте ответы:')

        submitMock.mockRejectedValueOnce(refusal(503))
        await form.submit()
        expect(form.submitFailure.value).toBe('busy')
        expect(form.fieldErrors.value).toEqual({})

        submitMock.mockRejectedValueOnce(refusal(0))
        await form.submit()
        expect(form.submitFailure.value).toBe('error')
        expect(form.closedReason.value).toBeNull()
    })

    it('replaces the form by a closed state when a submission is refused as closed, and marks an accepted one', async () => {
        fetchMock.mockResolvedValue(definition)
        const form = useForm('f1', 't')

        await form.load()

        submitMock.mockRejectedValueOnce(refusal(409))
        await form.submit()
        expect(form.closedReason.value).toBe('closed')
        expect(form.text('closed_title')).toBe('Закрыто')

        submitMock.mockResolvedValueOnce({ status: 'accepted', submission_id: 's' })
        await form.submit()
        expect(form.submitted.value).toBe(true)
    })
})

describe('the retry button name of the wordless state', () => {
    it('uses the server error text when texts were received', async () => {
        fetchMock.mockResolvedValue({ ...definition, texts: { ...texts, error: 'Ошибка' } })
        const form = useForm('f1', 't', 'uk')

        await form.load()

        expect(form.retryButtonLabel.value).toBe('Ошибка')
    })

    it.each([
        ['ru', 'Повторить'],
        ['uk', 'Спробувати ще раз'],
        ['en', 'Try again'],
        ['ru-RU', 'Повторить'],
        ['de', 'Try again'],
        [null, 'Try again'],
    ])('uses a constant label for Telegram language %s when no texts ever came', async (languageCode, label) => {
        fetchMock.mockRejectedValue(refusal(0))
        const form = useForm('f1', 't', languageCode)

        await form.load()

        expect(form.unavailable.value).toBe(true)
        expect(form.retryButtonLabel.value).toBe(label)
    })
})

describe('refusals without server texts: sign-in and throttle', () => {
    it.each([
        ['ru', 401, 'reopen', 'Откройте форму заново из чата'],
        ['uk', 401, 'reopen', 'Відкрийте форму заново з чату'],
        ['en', 401, 'reopen', 'Reopen the form from the chat'],
        ['ru', 429, 'throttled', 'Слишком много попыток, попробуйте через минуту'],
        ['uk', 429, 'throttled', 'Забагато спроб, спробуйте за хвилину'],
        [null, 429, 'throttled', 'Too many attempts, try again in a minute'],
    ])('opening for %s with a %i says the notice; only a 429 offers a retry', async (language, status, kind, message) => {
        fetchMock.mockRejectedValue(refusal(status))
        const form = useForm('f1', 't', language)

        await form.load()

        expect(form.notice.value).toBe(kind)
        expect(form.noticeText.value).toBe(message)
        expect(form.unavailable.value).toBe(status === 429)
    })

    it('keeps the form on a throttled submission and replaces it on a refused sign-in', async () => {
        fetchMock.mockResolvedValue(definition)
        const form = useForm('f1', 't', 'ru')
        await form.load()

        submitMock.mockRejectedValueOnce(refusal(429))
        await form.submit()
        expect(form.notice.value).toBe('throttled')
        expect(form.submitFailure.value).toBeNull()
        expect(form.closedReason.value).toBeNull()

        submitMock.mockRejectedValueOnce(refusal(401))
        await form.submit()
        expect(form.notice.value).toBe('reopen')
        expect(form.noticeText.value).toBe('Откройте форму заново из чата')
    })
})
