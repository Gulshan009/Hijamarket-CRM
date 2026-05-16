'use strict';
const MANIFEST = 'flutter-app-manifest';
const TEMP = 'flutter-temp-cache';
const CACHE_NAME = 'flutter-app-cache';

const RESOURCES = {"assets/AssetManifest.bin": "d1293d33b565745420698816627405d9",
"assets/AssetManifest.bin.json": "7a4486e3bb13788183a660e2e9c95496",
"assets/AssetManifest.json": "f6b2acc4cf8ef028fd1897a769d8834f",
"assets/assets/blue-search-not-found.json": "81246ebea15fa2381ff363a7ed876939",
"assets/assets/fonts/HindSiliguri-Bold.ttf": "1b35dc941818905dd4bf5c1ab017b13a",
"assets/assets/fonts/HindSiliguri-Light.ttf": "7847e4734046f8587084a218322c286c",
"assets/assets/fonts/HindSiliguri-Medium.ttf": "ab7cb6cc765db7a5acf1827b935cf26c",
"assets/assets/fonts/HindSiliguri-Regular.ttf": "a8d8f1d83c427fcc7a34593e92ecd093",
"assets/assets/fonts/HindSiliguri-SemiBold.ttf": "2f26f0c4bfec6c5cfe82deec842d964a",
"assets/assets/icons/agcallerlogo.png": "0cbd6b02b2b759948855781e6bb75f5d",
"assets/assets/icons/avtar0.jpeg": "bf8f5fcea651fa254a10976f17ed74e2",
"assets/assets/icons/avtar1.jpeg": "705f91f085d24e7c976db7a6af929dde",
"assets/assets/icons/avtar2.jpeg": "12a97b45bff2a91924e1c1a695b12f8e",
"assets/assets/icons/avtar3.jpeg": "55f651e8d70ebe380b63f2e0c7dec35d",
"assets/assets/icons/avtar4.jpeg": "b0dc467d55b5c16d97626b159f738786",
"assets/assets/icons/avtar5.jpeg": "c9ef6dd59cf128809e9af5553c996f02",
"assets/assets/icons/clmicon.png": "c650fa4af5cd92dfb589ec2a271bae9b",
"assets/assets/icons/loginlogo.jpeg": "3b6cbed20446e16e96832bc55a9764a7",
"assets/assets/icons/newleadicon.png": "58c0ca7e953d0f76980cd1640a9b878f",
"assets/assets/icons/privacy_policy.html": "a52a54256cad5dd1fda85c3b4cfd1301",
"assets/assets/icons/uploadicon.png": "ee8a7027719a490bdf388a75698a65ee",
"assets/assets/icons/whatsappblack.png": "bb8da57dbac846de2a34a1223073848c",
"assets/assets/icons/whatsappwhite.png": "96b1623c6b1065a0b6e0e28f13d4c4e9",
"assets/assets/icons/xacapplogo.png": "a4bd22aaf89ec86a0f4010a56cd37615",
"assets/assets/loginpage_animation.json": "f70b0e4ede075bd4590200a18eca1a70",
"assets/assets/notfound.json": "89de99e29c7d1e974f925d67feaf66e0",
"assets/FontManifest.json": "e1e1774916af78c143620dd24c62d1f5",
"assets/fonts/MaterialIcons-Regular.otf": "b651496c633bd04c140b6086f703a68b",
"assets/NOTICES": "b1b0cee7454acb397838a1586cdab20e",
"assets/packages/csc_picker/lib/assets/country.json": "11b8187fd184a2d648d6b5be8c5e9908",
"assets/packages/cupertino_icons/assets/CupertinoIcons.ttf": "f1126486ccebd15d203af7169b536fc2",
"assets/shaders/ink_sparkle.frag": "ecc85a2e95f5e9f53123dcaf8cb9b6ce",
"canvaskit/canvaskit.js": "728b2d477d9b8c14593d4f9b82b484f3",
"canvaskit/canvaskit.js.symbols": "27361387bc24144b46a745f1afe92b50",
"canvaskit/canvaskit.wasm": "a37f2b0af4995714de856e21e882325c",
"canvaskit/chromium/canvaskit.js": "8191e843020c832c9cf8852a4b909d4c",
"canvaskit/chromium/canvaskit.js.symbols": "f7c5e5502d577306fb6d530b1864ff86",
"canvaskit/chromium/canvaskit.wasm": "c054c2c892172308ca5a0bd1d7a7754b",
"canvaskit/skwasm.js": "ea559890a088fe28b4ddf70e17e60052",
"canvaskit/skwasm.js.symbols": "9fe690d47b904d72c7d020bd303adf16",
"canvaskit/skwasm.wasm": "1c93738510f202d9ff44d36a4760126b",
"favicon.png": "5dcef449791fa27946b3d35ad8803796",
"flutter.js": "83d881c1dbb6d6bcd6b42e274605b69c",
"flutter_bootstrap.js": "2e02f55bc405febd98c2f73572bd9c53",
"icons/Icon-192.png": "ac9a721a12bbc803b44f645561ecb1e1",
"icons/Icon-512.png": "96e752610906ba2a93c65f8abe1645f1",
"icons/Icon-maskable-192.png": "c457ef57daa1d16f64b27b786ec2ea3c",
"icons/Icon-maskable-512.png": "301a7604d45b3e739efc881eb04896ea",
"index.html": "78d1c1dfb608ae6951f86b9d703fdeeb",
"/": "78d1c1dfb608ae6951f86b9d703fdeeb",
"main.dart.js": "8b863557972d78b49a1561d26a344ca9",
"manifest.json": "ee530be0d31d74098b0f72095cdbf123",
"splash/img/dark-1x.png": "f73cbf56a7ea9d1a9ff8897766e61372",
"splash/img/dark-2x.png": "69e3b0847b33da1f1c7ea0bfb769d5b7",
"splash/img/dark-3x.png": "bd9505c2c13d2f0e15c6564454af721f",
"splash/img/dark-4x.png": "529f3358e1709a83b38c0bde996a3fd6",
"splash/img/light-1x.png": "f73cbf56a7ea9d1a9ff8897766e61372",
"splash/img/light-2x.png": "69e3b0847b33da1f1c7ea0bfb769d5b7",
"splash/img/light-3x.png": "bd9505c2c13d2f0e15c6564454af721f",
"splash/img/light-4x.png": "529f3358e1709a83b38c0bde996a3fd6",
"splash/style.css": "b1c72e048eedf5ed7b3b12a54fd36854",
"version.json": "8836f3e4369df1a335fbd1010932c16c"};
// The application shell files that are downloaded before a service worker can
// start.
const CORE = ["main.dart.js",
"index.html",
"flutter_bootstrap.js",
"assets/AssetManifest.bin.json",
"assets/FontManifest.json"];

// During install, the TEMP cache is populated with the application shell files.
self.addEventListener("install", (event) => {
  self.skipWaiting();
  return event.waitUntil(
    caches.open(TEMP).then((cache) => {
      return cache.addAll(
        CORE.map((value) => new Request(value, {'cache': 'reload'})));
    })
  );
});
// During activate, the cache is populated with the temp files downloaded in
// install. If this service worker is upgrading from one with a saved
// MANIFEST, then use this to retain unchanged resource files.
self.addEventListener("activate", function(event) {
  return event.waitUntil(async function() {
    try {
      var contentCache = await caches.open(CACHE_NAME);
      var tempCache = await caches.open(TEMP);
      var manifestCache = await caches.open(MANIFEST);
      var manifest = await manifestCache.match('manifest');
      // When there is no prior manifest, clear the entire cache.
      if (!manifest) {
        await caches.delete(CACHE_NAME);
        contentCache = await caches.open(CACHE_NAME);
        for (var request of await tempCache.keys()) {
          var response = await tempCache.match(request);
          await contentCache.put(request, response);
        }
        await caches.delete(TEMP);
        // Save the manifest to make future upgrades efficient.
        await manifestCache.put('manifest', new Response(JSON.stringify(RESOURCES)));
        // Claim client to enable caching on first launch
        self.clients.claim();
        return;
      }
      var oldManifest = await manifest.json();
      var origin = self.location.origin;
      for (var request of await contentCache.keys()) {
        var key = request.url.substring(origin.length + 1);
        if (key == "") {
          key = "/";
        }
        // If a resource from the old manifest is not in the new cache, or if
        // the MD5 sum has changed, delete it. Otherwise the resource is left
        // in the cache and can be reused by the new service worker.
        if (!RESOURCES[key] || RESOURCES[key] != oldManifest[key]) {
          await contentCache.delete(request);
        }
      }
      // Populate the cache with the app shell TEMP files, potentially overwriting
      // cache files preserved above.
      for (var request of await tempCache.keys()) {
        var response = await tempCache.match(request);
        await contentCache.put(request, response);
      }
      await caches.delete(TEMP);
      // Save the manifest to make future upgrades efficient.
      await manifestCache.put('manifest', new Response(JSON.stringify(RESOURCES)));
      // Claim client to enable caching on first launch
      self.clients.claim();
      return;
    } catch (err) {
      // On an unhandled exception the state of the cache cannot be guaranteed.
      console.error('Failed to upgrade service worker: ' + err);
      await caches.delete(CACHE_NAME);
      await caches.delete(TEMP);
      await caches.delete(MANIFEST);
    }
  }());
});
// The fetch handler redirects requests for RESOURCE files to the service
// worker cache.
self.addEventListener("fetch", (event) => {
  if (event.request.method !== 'GET') {
    return;
  }
  var origin = self.location.origin;
  var key = event.request.url.substring(origin.length + 1);
  // Redirect URLs to the index.html
  if (key.indexOf('?v=') != -1) {
    key = key.split('?v=')[0];
  }
  if (event.request.url == origin || event.request.url.startsWith(origin + '/#') || key == '') {
    key = '/';
  }
  // If the URL is not the RESOURCE list then return to signal that the
  // browser should take over.
  if (!RESOURCES[key]) {
    return;
  }
  // If the URL is the index.html, perform an online-first request.
  if (key == '/') {
    return onlineFirst(event);
  }
  event.respondWith(caches.open(CACHE_NAME)
    .then((cache) =>  {
      return cache.match(event.request).then((response) => {
        // Either respond with the cached resource, or perform a fetch and
        // lazily populate the cache only if the resource was successfully fetched.
        return response || fetch(event.request).then((response) => {
          if (response && Boolean(response.ok)) {
            cache.put(event.request, response.clone());
          }
          return response;
        });
      })
    })
  );
});
self.addEventListener('message', (event) => {
  // SkipWaiting can be used to immediately activate a waiting service worker.
  // This will also require a page refresh triggered by the main worker.
  if (event.data === 'skipWaiting') {
    self.skipWaiting();
    return;
  }
  if (event.data === 'downloadOffline') {
    downloadOffline();
    return;
  }
});
// Download offline will check the RESOURCES for all files not in the cache
// and populate them.
async function downloadOffline() {
  var resources = [];
  var contentCache = await caches.open(CACHE_NAME);
  var currentContent = {};
  for (var request of await contentCache.keys()) {
    var key = request.url.substring(origin.length + 1);
    if (key == "") {
      key = "/";
    }
    currentContent[key] = true;
  }
  for (var resourceKey of Object.keys(RESOURCES)) {
    if (!currentContent[resourceKey]) {
      resources.push(resourceKey);
    }
  }
  return contentCache.addAll(resources);
}
// Attempt to download the resource online before falling back to
// the offline cache.
function onlineFirst(event) {
  return event.respondWith(
    fetch(event.request).then((response) => {
      return caches.open(CACHE_NAME).then((cache) => {
        cache.put(event.request, response.clone());
        return response;
      });
    }).catch((error) => {
      return caches.open(CACHE_NAME).then((cache) => {
        return cache.match(event.request).then((response) => {
          if (response != null) {
            return response;
          }
          throw error;
        });
      });
    })
  );
}
