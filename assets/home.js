(() => {
    const { activityPublic, links, sources, newSourceName, tokens, newTokenName, mcpUrl, graph } = JSON.parse(document.querySelector('#home-data').textContent);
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

            // Renames a data source in place.
            async function setSourceName(source, name) {
                const body = new FormData();
                body.append('source_id', source.source_id);
                body.append('name', name);
                let answer = null;
                try {
                    const response = await fetch('/sources', { method: 'POST', body });
                    answer = await response.json();
                    if (!response.ok) throw new Error(answer.error);
                } catch (error) {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: answer?.error ?? '名前を変更できませんでした。' });
                    return;
                }
                Object.assign(source, answer.source);
            }

            const sourceDialog = Vue.ref(false);
            const sourceName = Vue.ref(newSourceName);

            // The default name is the one of new_source_name() of the server, or with the next number after a data source is issued on the page.
            function openSourceDialog() {
                const names = new Set(sourceRows.map(source => source.name));
                let name = newSourceName;
                for (let number = 2; names.has(name); number++) name = '新しいデータソース ' + number;
                sourceName.value = name;
                sourceDialog.value = true;
            }

            // Issues a data source ID with the name and adds it to the table.
            async function createSource() {
                const body = new FormData();
                body.append('name', sourceName.value);
                let answer = null;
                try {
                    const response = await fetch('/sources', { method: 'POST', body });
                    answer = await response.json();
                    if (!response.ok) throw new Error(answer.error);
                } catch (error) {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: answer?.error ?? 'データソース ID を発行できませんでした。' });
                    return;
                }
                sourceRows.push(answer.source);
                sourceDialog.value = false;
            }

            const tokenRows = Vue.reactive(tokens);

            // Switches an access token in place, the toggle follows the answer of the server.
            async function setTokenEnabled(token, enabled) {
                let answer;
                try {
                    answer = await workPostJson('/access-token', { action: 'enabled', id: token.id, enabled }, 'アクセストークンを切り替えられませんでした。');
                } catch (error) {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: error.message });
                    return;
                }
                Object.assign(token, answer.token);
            }

            const tokenDialog = Vue.ref(false);
            const tokenName = Vue.ref(newTokenName);

            function openTokenDialog() {
                tokenName.value = newTokenName;
                tokenDialog.value = true;
            }

            // Issues an access token by hand with the name and goes to its page.
            async function issueToken() {
                let answer;
                try {
                    answer = await workPostJson('/access-token', { action: 'issue', name: tokenName.value }, 'アクセストークンを発行できませんでした。');
                } catch (error) {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: error.message });
                    return;
                }
                location.assign('/access-token?' + answer.id);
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
                activityPublic: activityPublicValue, setActivityPublic, links, sources: sourceRows, graph, setSourceEnabled, setSourceName,
                sourceDialog, sourceName, openSourceDialog, createSource,
                tokens: tokenRows, mcpUrl, setTokenEnabled, tokenDialog, tokenName, openTokenDialog, issueToken, time: workTime,
                accountDialog, accountEmail, accountDeleting, deleteAccount,
            };
        },
    });

    app.component('home-copy-button', WorkCopyButton);

    app.use(Quasar, { config: { dark: true } });
    app.mount('#home-app');
})();
