(() => {
    if (!('serviceWorker' in navigator) || !window.isSecureContext) return;
    const scriptUrl = document.currentScript && document.currentScript.src;
    if (!scriptUrl) return;
    const workerUrl = new URL('../service-worker.js', scriptUrl);
    window.addEventListener('load', () => {
        navigator.serviceWorker.register(workerUrl.href).catch(error => {
            console.warn('Offline shell registration failed.', error);
        });
    });
})();
