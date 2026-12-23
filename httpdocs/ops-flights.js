(() => {
    'use strict';

    const widget = document.createElement('script');
    widget.src = new URL('widgets/flights.js', document.currentScript.src).href;
    document.head.append(widget);
})();
