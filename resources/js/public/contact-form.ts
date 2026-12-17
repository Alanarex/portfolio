// Validation côté navigateur du formulaire de contact. Le serveur revalide toujours : ces messages
// n'évitent qu'un aller-retour et reprennent les mêmes règles (nom, e-mail, message d'au moins 10 caractères).
const form = document.querySelector<HTMLFormElement>('[data-contact-form]');

if (form) {
    const fields = {
        name: form.querySelector<HTMLInputElement>('#contact-name'),
        email: form.querySelector<HTMLInputElement>('#contact-email'),
        message: form.querySelector<HTMLTextAreaElement>('#contact-message'),
    };
    const text = form.dataset;
    const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    const messageFor = (key: keyof typeof fields): string => {
        const value = (fields[key]?.value ?? '').trim();
        if (key === 'name') {
            return value === '' ? (text.msgName ?? '') : '';
        }
        if (key === 'email') {
            if (value === '') {
                return text.msgEmailRequired ?? '';
            }

            return emailPattern.test(value) ? '' : (text.msgEmailInvalid ?? '');
        }
        if (value === '') {
            return text.msgMessage ?? '';
        }

        return value.length < 10 ? (text.msgMessageMin ?? '') : '';
    };

    const show = (key: keyof typeof fields, message: string): void => {
        const input = fields[key];
        const target = form.querySelector<HTMLElement>(`[data-error-for="contact-${key}"]`);
        if (!input || !target) {
            return;
        }
        const wrapper = input.closest('.field');
        target.textContent = message;
        target.hidden = message === '';
        wrapper?.classList.toggle('field--error', message !== '');
        if (message === '') {
            input.removeAttribute('aria-invalid');
            input.removeAttribute('aria-describedby');
        } else {
            input.setAttribute('aria-invalid', 'true');
            input.setAttribute('aria-describedby', target.id);
            // Le message serveur éventuel est remplacé par celui du navigateur.
            form.querySelector<HTMLElement>(`#contact-${key}-error`)?.setAttribute('hidden', '');
        }
    };

    (Object.keys(fields) as Array<keyof typeof fields>).forEach((key) => {
        fields[key]?.addEventListener('blur', () => show(key, messageFor(key)));
        fields[key]?.addEventListener('input', () => {
            if (fields[key]?.getAttribute('aria-invalid') === 'true') {
                show(key, messageFor(key));
            }
        });
    });

    form.addEventListener('submit', (event) => {
        let firstInvalid: HTMLElement | null = null;
        (Object.keys(fields) as Array<keyof typeof fields>).forEach((key) => {
            const message = messageFor(key);
            show(key, message);
            if (message !== '' && firstInvalid === null) {
                firstInvalid = fields[key];
            }
        });
        event.preventDefault();
        if (firstInvalid !== null) {
            (firstInvalid as HTMLElement).focus();

            return;
        }
        void send();
    });

    // Envoi sans rechargement : le visiteur reste sur le formulaire et voit son message confirmé.
    const sent = document.querySelector<HTMLElement>('[data-contact-sent]');
    const submit = form.querySelector<HTMLButtonElement>('[data-contact-submit]');
    const submitLabel = form.querySelector<HTMLElement>('[data-contact-submit-label]');
    const failure = form.querySelector<HTMLElement>('[data-contact-failure]');
    const idleLabel = submitLabel?.textContent ?? '';
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let sending = false;

    const setBusy = (busy: boolean): void => {
        sending = busy;
        form.setAttribute('aria-busy', String(busy));
        submit?.toggleAttribute('disabled', busy);
        submit?.classList.toggle('is-loading', busy);
        if (submitLabel) {
            submitLabel.textContent = busy ? (text.msgSending ?? idleLabel) : idleLabel;
        }
    };

    const fail = (message: string): void => {
        if (failure) {
            failure.textContent = message;
            failure.hidden = message === '';
        }
    };

    // Fondu sortant de `from`, puis fondu entrant de `to`, sans faire sauter la page.
    const swap = (from: HTMLElement, to: HTMLElement, focusTarget: HTMLElement): void => {
        const finish = (): void => {
            from.hidden = true;
            from.classList.remove('is-leaving');
            to.hidden = false;
            to.classList.add('is-entering');
            to.addEventListener('animationend', () => to.classList.remove('is-entering'), { once: true });
            focusTarget.focus({ preventScroll: true });
            to.scrollIntoView({ block: 'nearest', behavior: reduceMotion ? 'auto' : 'smooth' });
        };
        if (reduceMotion) {
            finish();

            return;
        }
        from.classList.add('is-leaving');
        window.setTimeout(finish, 260);
    };

    const fillRecap = (data: FormData): void => {
        sent?.querySelectorAll<HTMLElement>('[data-sent-field]').forEach((el) => {
            const value = String(data.get(el.dataset.sentField ?? '') ?? '').trim();
            el.textContent = value;
            if (el.dataset.sentField === 'subject') {
                el.hidden = value === '';
                const label = sent.querySelector<HTMLElement>('[data-sent-subject-label]');
                if (label) {
                    label.hidden = value === '';
                }
            }
        });
    };

    async function send(): Promise<void> {
        if (sending || !sent) {
            if (!sent) {
                form.submit();
            }

            return;
        }
        fail('');
        setBusy(true);
        const data = new FormData(form);
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (response.ok) {
                fillRecap(data);
                swap(form, sent, sent);
                form.reset();

                return;
            }
            if (response.status === 422) {
                const body = (await response.json()) as { errors?: Record<string, string[]> };
                let first: HTMLElement | null = null;
                (Object.keys(fields) as Array<keyof typeof fields>).forEach((key) => {
                    const message = body.errors?.[key]?.[0] ?? '';
                    show(key, message);
                    if (message !== '' && first === null) {
                        first = fields[key];
                    }
                });
                (first as HTMLElement | null)?.focus();

                return;
            }
            fail(response.status === 429 ? (text.msgThrottled ?? '') : (text.msgFailed ?? ''));
        } catch {
            fail(text.msgFailed ?? '');
        } finally {
            setBusy(false);
        }
    }

    sent?.querySelector<HTMLButtonElement>('[data-contact-again]')?.addEventListener('click', () => {
        swap(sent, form, fields.name ?? form);
    });
}
