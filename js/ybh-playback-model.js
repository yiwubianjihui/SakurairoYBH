/* YBH listening · D17. Each play attempt has a track ID and an operation number. */
(() => {
  'use strict';
  const PHASE = {
    EMPTY: 'empty',
    PAUSED: 'paused',
    PENDING: 'pending',
    PLAYING: 'playing',
    FAILED: 'failed',
  };

  function isValidId(value) {
    return typeof value === 'string' && /\S/.test(value);
  }

  function makeState(id, op, phase, reason) {
    return { id: id, op: op, phase: phase, reason: reason };
  }

  function matchesCurrent(state, event) {
    return event.id === state.id && event.op === state.op;
  }

  function initial(id) {
    if (isValidId(id)) {
      return makeState(id, 0, PHASE.PAUSED, null);
    }
    return makeState(null, 0, PHASE.EMPTY, null);
  }

  function transition(state, event) {
    if (event === null || typeof event !== 'object' || typeof event.type !== 'string') {
      return state;
    }

    switch (event.type) {
      case 'select': {
        if (!isValidId(event.id)) return state;
        const phase = event.run === true ? PHASE.PENDING : PHASE.PAUSED;
        return makeState(event.id, state.op + 1, phase, null);
      }

      case 'play': {
        if (state.phase !== PHASE.PAUSED && state.phase !== PHASE.FAILED) return state;
        return makeState(state.id, state.op + 1, PHASE.PENDING, null);
      }

      case 'pause':
      case 'otherPlay': {
        if (state.phase !== PHASE.PENDING && state.phase !== PHASE.PLAYING) return state;
        return makeState(state.id, state.op + 1, PHASE.PAUSED, null);
      }

      case 'started': {
        if (state.phase !== PHASE.PENDING || !matchesCurrent(state, event)) return state;
        return makeState(state.id, state.op, PHASE.PLAYING, null);
      }

      case 'rejected': {
        if (state.phase !== PHASE.PENDING || !matchesCurrent(state, event)) return state;
        if (event.name === 'AbortError') {
          return makeState(state.id, state.op, PHASE.PAUSED, null);
        }
        let reason = 'unknown';
        if (event.name === 'NotAllowedError') reason = 'blocked';
        else if (event.name === 'NotSupportedError') reason = 'unsupported';
        return makeState(state.id, state.op, PHASE.FAILED, reason);
      }

      case 'error': {
        if ((state.phase !== PHASE.PENDING && state.phase !== PHASE.PLAYING)
          || !matchesCurrent(state, event)) {
          return state;
        }
        const code = event.code;
        if (typeof code === 'number' && code === 1) {
          return makeState(state.id, state.op, PHASE.PAUSED, null);
        }
        let reason = 'unknown';
        if (typeof code === 'number' && code === 2) reason = 'network';
        else if (typeof code === 'number' && code === 3) reason = 'decode';
        else if (typeof code === 'number' && code === 4) reason = 'unsupported';
        return makeState(state.id, state.op, PHASE.FAILED, reason);
      }

      default:
        return state;
    }
  }
  window.YBHPlaybackModel=Object.freeze({initial,transition});
})();
