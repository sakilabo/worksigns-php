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
            return {
                ...data,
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
