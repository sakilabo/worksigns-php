(() => {
    const { activityPublic, links, sources, graph } = JSON.parse(document.querySelector('#home-data').textContent);
    const app = Vue.createApp({
        template: '#home-template',
        setup() {
            return { activityPublic: Vue.ref(activityPublic), links, sources, graph };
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
