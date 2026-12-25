// @author Florent HAZARD <f.hazard@sowapps.com>
// Runs in the sound thread of the browser. Hands over what the microphone gives, nothing else.
registerProcessor('sohub-recorder', class extends AudioWorkletProcessor {
    process(inputs) {
        const [channel] = inputs[0];
        if (channel) this.port.postMessage(channel.slice(0));
        return true;
    }
});
