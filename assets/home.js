(() => {
    const { activityPublic, links, sources, graph } = JSON.parse(document.querySelector('#home-data').textContent);
    const app = Vue.createApp({
        template: '#home-template',
        setup() {
            const sourceRows = Vue.reactive(sources);

            // Switches a data source in place, the toggle follows the answer of the server.
            async function setSourceEnabled(source, enabled) {
                const body = new FormData();
                body.append('source_id', source.source_id);
                if (enabled) body.append('enabled', '1');
                let answer = null;
                try {
                    const response = await fetch('/sources', { method: 'POST', body });
                    answer = await response.json();
                    if (!response.ok) throw new Error(answer.error);
                } catch (error) {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: answer?.error ?? 'データソースを切り替えられませんでした。' });
                    return;
                }
                source.enabled = answer.enabled;
            }

            const activityPublicValue = Vue.ref(activityPublic);

            // Sets the publication of the activity in place, the toggle follows the answer of the server.
            async function setActivityPublic(enabled) {
                const body = new FormData();
                if (enabled) body.append('activity_public', '1');
                let answer = null;
                try {
                    const response = await fetch('/home', { method: 'POST', body });
                    answer = await response.json();
                    if (!response.ok) throw new Error(answer.error);
                } catch (error) {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: answer?.error ?? '公開の設定を変更できませんでした。' });
                    return;
                }
                activityPublicValue.value = answer.activityPublic;
            }

            const accountDialog = Vue.ref(false);
            const accountEmail = Vue.ref('');
            const accountDeleting = Vue.ref(false);

            // Deletes the account when the email address is the one of the account, and goes to the top page.
            async function deleteAccount() {
                const body = new FormData();
                body.append('email', accountEmail.value);
                accountDeleting.value = true;
                let answer = null;
                try {
                    const response = await fetch('/account', { method: 'POST', body });
                    answer = await response.json();
                    if (!response.ok) throw new Error(answer.error);
                } catch (error) {
                    accountDeleting.value = false;
                    Quasar.Notify.create({ type: 'negative', icon: false, message: answer?.error ?? 'アカウントを削除できませんでした。' });
                    return;
                }
                location.assign('/');
            }

            return {
                activityPublic: activityPublicValue, setActivityPublic, links, sources: sourceRows, graph, setSourceEnabled,
                accountDialog, accountEmail, accountDeleting, deleteAccount,
            };
        },
    });

    app.component('home-copy-button', {
        template: '#home-copy-button-template',
        props: {
            value: { type: String, required: true },
            name: { type: String, required: true },
            label: { type: String, required: true },
        },
        setup(props) {
            async function copy() {
                try {
                    await Quasar.copyToClipboard(props.value);
                } catch {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: props.name + ' をコピーできませんでした。' });
                    return;
                }
                Quasar.Notify.create({ type: 'positive', icon: false, message: props.name + ' をコピーしました。' });
            }

            return { copy };
        },
    });

    app.use(Quasar, { config: { dark: true } });
    app.mount('#home-app');
})();
