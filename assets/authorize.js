(() => {
    const data = JSON.parse(document.querySelector('#authorize-data').textContent);
    const app = Vue.createApp({
        template: '#authorize-template',
        setup() {
            // The default data source: an existing one, a new one or none. A new one is the first choice.
            const sourceOptions = [
                { label: '新しいデータソースを追加', value: 'new' },
                ...data.sources,
                { label: 'なし', value: '' },
            ];
            // Without a login the Turnstile widget puts its token into the login form as the field cf-turnstile-response. Without the site key Turnstile is not used.
            const turnstile = Vue.ref(null);
            let widget = null;
            Vue.onMounted(() => {
                if (!data.loggedIn && data.turnstileSiteKey !== null) widget = window.turnstile.render(turnstile.value, { sitekey: data.turnstileSiteKey, theme: 'dark' });
            });
            const message = Vue.ref(null);
            const sending = Vue.ref(false);

            // Sends the login URL by mail without leaving the page. After the mail the page shows the message instead of the form.
            // A token of Turnstile works once, the widget is reset for another try.
            async function send(event) {
                sending.value = true;
                let answer = null;
                try {
                    const response = await fetch('/authorize', { method: 'POST', body: new FormData(event.target) });
                    answer = await response.json();
                    if (!response.ok) throw new Error(answer.error);
                } catch (error) {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: answer?.error ?? 'ログインURLを送信できませんでした。' });
                    if (widget !== null) window.turnstile.reset(widget);
                    sending.value = false;
                    return;
                }
                if (widget !== null) window.turnstile.remove(widget);
                message.value = answer.message;
            }

            return {
                ...data,
                turnstile,
                message,
                sending,
                send,
                email: Vue.ref(''),
                name: Vue.ref(data.name),
                source: Vue.ref('new'),
                sourceName: Vue.ref(data.newSourceName),
                sourceOptions,
            };
        },
    });
    app.use(Quasar, { config: { dark: true } });
    app.mount('#authorize-app');
})();
