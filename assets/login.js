(() => {
    const { message } = JSON.parse(document.querySelector('#login-data').textContent);
    const app = Vue.createApp({
        template: '#login-template',
        setup() {
            return { email: Vue.ref(''), message };
        },
    });
    app.use(Quasar, { config: { dark: true } });
    app.mount('#login-app');
})();
