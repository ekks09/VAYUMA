(function () {
  'use strict';

  var DB_NAME = 'vayuma_agro_offline_v1';
  var DB_VERSION = 1;
  var STORE_WEATHER = 'weather_snapshots';
  var STORE_CALENDAR = 'calendar_snapshots';
  var STORE_MUTATIONS = 'calendar_mutation_queue';

  function openDb() {
    return new Promise(function (resolve, reject) {
      if (typeof indexedDB === 'undefined') {
        reject(new Error('IndexedDB unsupported'));
        return;
      }
      var req = indexedDB.open(DB_NAME, DB_VERSION);
      req.onupgradeneeded = function (event) {
        var db = event.target.result;
        if (!db.objectStoreNames.contains(STORE_WEATHER)) {
          db.createObjectStore(STORE_WEATHER, { keyPath: 'key' });
        }
        if (!db.objectStoreNames.contains(STORE_CALENDAR)) {
          db.createObjectStore(STORE_CALENDAR, { keyPath: 'key' });
        }
        if (!db.objectStoreNames.contains(STORE_MUTATIONS)) {
          var mStore = db.createObjectStore(STORE_MUTATIONS, { keyPath: 'client_mutation_id' });
          mStore.createIndex('created_at', 'created_at', { unique: false });
        }
      };
      req.onsuccess = function () {
        resolve(req.result);
      };
      req.onerror = function () {
        reject(req.error || new Error('IndexedDB open failed'));
      };
    });
  }

  function uuidV4() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return window.crypto.randomUUID();
    }
    var bytes = new Uint8Array(16);
    if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
      window.crypto.getRandomValues(bytes);
    } else {
      for (var i = 0; i < 16; i++) {
        bytes[i] = Math.floor(Math.random() * 256);
      }
    }
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    var hex = Array.from(bytes, function (b) {
      return b.toString(16).padStart(2, '0');
    }).join('');
    return (
      hex.slice(0, 8) + '-' +
      hex.slice(8, 12) + '-' +
      hex.slice(12, 16) + '-' +
      hex.slice(16, 20) + '-' +
      hex.slice(20)
    );
  }

  function putRecord(storeName, record) {
    return openDb().then(function (db) {
      return new Promise(function (resolve, reject) {
        var tx = db.transaction(storeName, 'readwrite');
        var store = tx.objectStore(storeName);
        store.put(record);
        tx.oncomplete = function () {
          db.close();
          resolve(record);
        };
        tx.onerror = function () {
          db.close();
          reject(tx.error);
        };
      });
    }).catch(function () {
      return null;
    });
  }

  function getRecord(storeName, key) {
    return openDb().then(function (db) {
      return new Promise(function (resolve, reject) {
        var tx = db.transaction(storeName, 'readonly');
        var store = tx.objectStore(storeName);
        var req = store.get(key);
        req.onsuccess = function () {
          db.close();
          resolve(req.result || null);
        };
        req.onerror = function () {
          db.close();
          reject(req.error);
        };
      });
    }).catch(function () {
      return null;
    });
  }

  function deleteRecord(storeName, key) {
    return openDb().then(function (db) {
      return new Promise(function (resolve, reject) {
        var tx = db.transaction(storeName, 'readwrite');
        tx.objectStore(storeName).delete(key);
        tx.oncomplete = function () {
          db.close();
          resolve(true);
        };
        tx.onerror = function () {
          db.close();
          reject(tx.error);
        };
      });
    }).catch(function () {
      return false;
    });
  }

  function listMutations() {
    return openDb().then(function (db) {
      return new Promise(function (resolve, reject) {
        var tx = db.transaction(STORE_MUTATIONS, 'readonly');
        var idx = tx.objectStore(STORE_MUTATIONS).index('created_at');
        var req = idx.getAll();
        req.onsuccess = function () {
          db.close();
          resolve(Array.isArray(req.result) ? req.result : []);
        };
        req.onerror = function () {
          db.close();
          reject(req.error);
        };
      });
    }).catch(function () {
      return [];
    });
  }

  var flushing = false;

  function flushMutationQueue(csrfToken, onProgress) {
    if (flushing || !navigator.onLine) {
      return Promise.resolve({ synced: 0, remaining: 0 });
    }
    flushing = true;
    return listMutations().then(function (items) {
      if (!items.length) {
        flushing = false;
        return { synced: 0, remaining: 0 };
      }
      var synced = 0;
      var chain = Promise.resolve();
      items.forEach(function (item) {
        chain = chain.then(function () {
          if (!navigator.onLine) {
            return;
          }
          var payload = Object.assign({}, item.payload || {}, {
            client_mutation_id: item.client_mutation_id,
            csrf_token: csrfToken || (item.payload && item.payload.csrf_token) || ''
          });
          return fetch(item.endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-CSRF-Token': payload.csrf_token
            },
            body: JSON.stringify(payload)
          }).then(function (resp) {
            return resp.json().then(function (json) {
              return { status: resp.status, json: json };
            });
          }).then(function (res) {
            if (res.json && res.json.ok) {
              synced += 1;
              return deleteRecord(STORE_MUTATIONS, item.client_mutation_id);
            }
            // Permanent validation/ownership errors (4xx except 401/403 CSRF) are dropped so queue never jams
            if (res.status >= 400 && res.status < 500 && res.status !== 401 && res.status !== 403) {
              return deleteRecord(STORE_MUTATIONS, item.client_mutation_id);
            }
          }).catch(function () {
            // Network drop mid-flush: keep item queued for next online event
          });
        });
      });

      return chain.then(function () {
        return listMutations();
      }).then(function (left) {
        flushing = false;
        var summary = { synced: synced, remaining: left.length };
        if (typeof onProgress === 'function') {
          onProgress(summary);
        }
        return summary;
      });
    }).catch(function () {
      flushing = false;
      return { synced: 0, remaining: 0 };
    });
  }

  window.VayumaOfflineStore = {
    uuid: uuidV4,
    saveWeatherSnapshot: function (userId, farmId, bundle) {
      if (!userId || !farmId || !bundle) return Promise.resolve(null);
      return putRecord(STORE_WEATHER, {
        key: 'wx:' + userId + ':' + farmId,
        user_id: userId,
        farm_id: farmId,
        saved_at: new Date().toISOString(),
        fetched_at: bundle.fetched_at || new Date().toISOString(),
        bundle: bundle
      });
    },
    getWeatherSnapshot: function (userId, farmId) {
      if (!userId || !farmId) return Promise.resolve(null);
      return getRecord(STORE_WEATHER, 'wx:' + userId + ':' + farmId);
    },
    saveCalendarSnapshot: function (userId, scopeKey, events) {
      if (!userId) return Promise.resolve(null);
      return putRecord(STORE_CALENDAR, {
        key: 'cal:' + userId + ':' + (scopeKey || 'all'),
        user_id: userId,
        saved_at: new Date().toISOString(),
        events: Array.isArray(events) ? events : []
      });
    },
    getCalendarSnapshot: function (userId, scopeKey) {
      if (!userId) return Promise.resolve(null);
      return getRecord(STORE_CALENDAR, 'cal:' + userId + ':' + (scopeKey || 'all'));
    },
    enqueueMutation: function (endpoint, payload) {
      var id = (payload && payload.client_mutation_id) ? payload.client_mutation_id : uuidV4();
      var entry = {
        client_mutation_id: id,
        endpoint: endpoint,
        payload: Object.assign({}, payload || {}, { client_mutation_id: id }),
        created_at: Date.now()
      };
      return putRecord(STORE_MUTATIONS, entry).then(function () {
        return entry;
      });
    },
    pendingCount: function () {
      return listMutations().then(function (list) {
        return list.length;
      });
    },
    flushQueue: flushMutationQueue
  };
})();
