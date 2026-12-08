// The copy button of the pages of Quasar, registered as home-copy-button with app.component('home-copy-button', WorkCopyButton).
// The template is the one of src/copy-button.php.
const WorkCopyButton = {
    template: '#copy-button-template',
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
};

// Formats a time of ISO 8601 of the server as yyyy-MM-dd HH:mm, and null as -.
function workTime(value) {
    return value === null || value === undefined ? '-' : value.slice(0, 16).replace('T', ' ');
}

// Sends the JSON of the body to the URL with POST and answers with the JSON of the response. An error throws an Error with the message of the server
// or the message.
async function workPostJson(url, body, message) {
    let answer = null;
    try {
        const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        answer = await response.json();
        if (!response.ok) throw new Error();
    } catch {
        throw new Error(answer?.error ?? message);
    }
    return answer;
}
