(() => {
    const data = JSON.parse(document.querySelector('#access-token-data').textContent);
    const app = Vue.createApp({
        template: '#access-token-template',
        setup() {
            const token = Vue.reactive(data.token);
            const sources = Vue.ref(data.sources);
            const sourceChoice = Vue.ref(token.default_source ?? '');
            const newSourceName = Vue.ref(data.newSourceName);

            // The choices of the default data source: the enabled data sources, the current one even when it is disabled, a new one and none.
            const sourceOptions = Vue.computed(() => [
                ...sources.value
                    .filter(source => source.enabled || source.source_id === token.default_source)
                    .map(source => ({ label: (source.name ?? '（名前なし）') + '（' + source.source_id + '）' + (source.enabled ? '' : '（無効）'), value: source.source_id })),
                { label: '新しいデータソースを追加', value: 'new' },
                { label: 'なし', value: '' },
            ]);

            // Sends a change of the token and shows the token of the answer. Returns whether it succeeded.
            async function send(body) {
                let answer;
                try {
                    answer = await workPostJson('/access-token', { id: token.id, ...body }, 'アクセストークンを変更できませんでした。');
                } catch (error) {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: error.message });
                    return false;
                }
                Object.assign(token, answer.token);
                sources.value = answer.sources;
                return true;
            }

            async function saveDefaultSource() {
                const body = sourceChoice.value === 'new'
                    ? { action: 'default_source', new_source_name: newSourceName.value }
                    : { action: 'default_source', source_id: sourceChoice.value === '' ? null : sourceChoice.value };
                if (!await send(body)) return;
                sourceChoice.value = token.default_source ?? '';
                Quasar.Notify.create({ type: 'positive', icon: false, message: 'デフォルトのデータソースを保存しました。' });
            }

            function setToolAllowed(name, allowed) {
                const denied = token.denied_tools.filter(tool => tool !== name);
                if (!allowed) denied.push(name);
                send({ action: 'denied_tools', denied_tools: denied });
            }

            const deleteDialog = Vue.ref(false);

            async function deleteToken() {
                try {
                    await workPostJson('/access-token', { id: token.id, action: 'delete' }, 'アクセストークンを削除できませんでした。');
                } catch (error) {
                    Quasar.Notify.create({ type: 'negative', icon: false, message: error.message });
                    return;
                }
                location.assign('/home');
            }

            return {
                token, tools: data.tools, mcpUrl: data.mcpUrl, time: workTime, send,
                sourceChoice, sourceOptions, newSourceName, saveDefaultSource, setToolAllowed, deleteDialog, deleteToken,
            };
        },
    });
    app.component('home-copy-button', WorkCopyButton);
    app.use(Quasar, { config: { dark: true } });
    app.mount('#access-token-app');
})();
