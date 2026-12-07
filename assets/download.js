(() => {
    const app = Vue.createApp({});
    app.use(Quasar, { config: { dark: true } });
    app.mount('#download-app');
})();
