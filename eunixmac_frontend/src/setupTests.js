import '@testing-library/jest-dom';

// jsdom doesn't implement matchMedia - without this, MUI's useMediaQuery
// (used by AdminDashboard and others) hangs tests that render it.
if (typeof window !== 'undefined' && !window.matchMedia) {
  window.matchMedia = (query) => ({
    matches: false,
    media: query,
    onchange: null,
    addListener: () => {},
    removeListener: () => {},
    addEventListener: () => {},
    removeEventListener: () => {},
    dispatchEvent: () => false,
  });
}