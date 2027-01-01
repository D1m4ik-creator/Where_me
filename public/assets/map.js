const teamClusterMaxZoom = 14;

async function renderMap(mapIds = null) {
  const content = app.querySelector('#page-content');
  content.innerHTML = `
    <section class="panel workspace-sheet">
      <header class="workspace-head">
        <div>
          <h1>Карта команды</h1>
          <p id="map-count" role="status">Загружаем участников…</p>
        </div>
        <button class="button" data-directory>${navIcon('list')}К списку</button>
      </header>
      <div class="map-toolbar">
        <span>${navIcon('pin')}Метки показывают примерный район</span>
        ${mapIds ? '<button class="link-button" data-map-all>Показать всех</button>' : ''}
      </div>
      <div class="map-frame"><div id="team-map" aria-label="Карта участников команды"></div></div>
    </section>`;
  content.querySelector('[data-directory]').onclick = () => { state.page = 'home'; render(); };
  content.querySelector('[data-map-all]')?.addEventListener('click', () => render());
  const frame = content.querySelector('#team-map');
  const count = content.querySelector('#map-count');
  try {
    const { users } = await api('/api/map/users');
    if (!content.isConnected) return;
    const features = mapFeatures(mapIds ? users.filter(user => mapIds.has(user.id)) : users);
    count.textContent = mapIds
      ? `На карте: ${features.length} из ${users.length}`
      : teamSummary(users);
    if (!features.length) {
      frame.innerHTML = `<div class="map-empty">
        <strong>${users.length ? 'Выбранных участников уже нет на карте' : 'На карте пока никого нет'}</strong>
        <p>${users.length ? 'Вернитесь к списку или покажите всю команду.' : 'Укажите город и страну в профиле, чтобы появиться на карте.'}</p>
        ${users.length ? '' : '<button class="button button-primary" data-map-profile>Открыть профиль</button>'}
      </div>`;
      frame.querySelector('[data-map-profile]')?.addEventListener('click', () => { state.page = 'profile'; render(); });
      return;
    }
    if (!window.maplibregl) throw new Error('Обновите страницу, чтобы снова загрузить карту.');
    frame.parentElement.dataset.loading = '';
    const map = new maplibregl.Map({
      container: frame,
      style: 'https://tiles.openfreemap.org/styles/positron',
      center: features[0].geometry.coordinates,
      zoom: features.length === 1 ? 9 : 2,
      attributionControl: false,
    });
    state.map = map;
    // Set the viewport before the first tile requests, especially on slow connections.
    if (features.length > 1) fitTeamMap(map, features);
    function hideLoading() {
      if (state.map === map) delete frame.parentElement.dataset.loading;
      map.off('render', checkMarkers);
      map.off('idle', hideLoading);
    }

    function checkMarkers() {
      if (state.map !== map) return;
      // A slow background tile must not keep the loader over visible markers.
      if (map.queryRenderedFeatures({ layers: ['team-clusters', 'team-points'] }).length) {
        hideLoading();
      }
    }

    map.once('idle', hideLoading);
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right');
    map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-left');

    let mapErrorNotified = false;
    map.on('error', (event) => {
      if (event.error && !mapErrorNotified && state.map === map) {
        hideLoading();
        mapErrorNotified = true;
        notify('Карта не загрузилась. Проверьте подключение к интернету.', 'error');
      }
    });

    map.on('load', () => {
      if (state.map !== map || state.page !== 'map') return;

      addTeamLayers(map, features);
      bindTeamMap(map);
      if ('loading' in frame.parentElement.dataset) map.on('render', checkMarkers);
      if (mapIds && features.length === 1) showMembers(map, features);
    });
  } catch (error) {
    if (!content.isConnected) return;
    delete frame.parentElement.dataset.loading;
    count.textContent = 'Карта недоступна';
    frame.innerHTML = `<div class="map-empty"><strong>Не удалось открыть карту</strong>
      <p>${escapeHtml(error.message)}</p><button class="button button-outline">Повторить</button></div>`;
    frame.querySelector('button').onclick = () => render(mapIds);
  }
}

function mapFeatures(users) {
  return users.map((user) => {
    if (user.latitude == null || user.longitude == null) return null;
    const latitude = Number(user.latitude);
    const longitude = Number(user.longitude);
    if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90
      || !Number.isFinite(longitude) || longitude < -180 || longitude > 180) {
      return null;
    }
    return {
      type: 'Feature',
      properties: {
        first_name: user.first_name || '',
        last_name: user.last_name || '',
        photo_url: user.photo_url || '',
        place: [user.city, user.country].filter(Boolean).join(', '),
      },
      geometry: { type: 'Point', coordinates: [longitude, latitude] },
    };
  }).filter(Boolean);
}

function addTeamLayers(map, features) {
  map.addSource('team-users', {
    type: 'geojson',
    data: { type: 'FeatureCollection', features },
    cluster: true,
    clusterRadius: 54,
    clusterMaxZoom: teamClusterMaxZoom,
  });
  map.addLayer({
    id: 'team-clusters',
    type: 'circle',
    source: 'team-users',
    filter: ['has', 'point_count'],
    paint: {
      'circle-color': '#17685e',
      'circle-radius': ['step', ['get', 'point_count'], 17, 10, 20, 50, 24, 100, 28],
      'circle-stroke-color': '#fffaf0',
      'circle-stroke-width': 3,
    },
  });
  map.addLayer({
    id: 'team-cluster-count',
    type: 'symbol',
    source: 'team-users',
    filter: ['has', 'point_count'],
    layout: {
      'text-field': ['get', 'point_count_abbreviated'],
      'text-font': ['Noto Sans Regular'],
      'text-size': 12,
    },
    paint: { 'text-color': '#fffaf0' },
  });
  map.addLayer({
    id: 'team-points-halo',
    type: 'circle',
    source: 'team-users',
    filter: ['!', ['has', 'point_count']],
    paint: {
      'circle-color': '#17685e',
      'circle-opacity': 0.18,
      'circle-radius': 14,
    },
  });
  map.addLayer({
    id: 'team-points',
    type: 'circle',
    source: 'team-users',
    filter: ['!', ['has', 'point_count']],
    paint: {
      'circle-color': '#17685e',
      'circle-radius': 8,
      'circle-stroke-color': '#fffaf0',
      'circle-stroke-width': 3,
    },
  });

  [
    ['background', 'background-color', '#f3eedf'],
    ['park', 'fill-color', '#dce8cf'],
    ['water', 'fill-color', '#d2e3dd'],
    ['landuse_residential', 'fill-color', '#eee9dc'],
    ['landcover_wood', 'fill-color', '#cbdcc3'],
  ].forEach(([layer, property, color]) => {
    if (map.getLayer(layer)) map.setPaintProperty(layer, property, color);
  });
}

function bindTeamMap(map) {
  ['team-clusters', 'team-points'].forEach((layer) => {
    map.on('mouseenter', layer, () => { map.getCanvas().style.cursor = 'pointer'; });
    map.on('mouseleave', layer, () => { map.getCanvas().style.cursor = ''; });
  });
  map.on('click', 'team-clusters', (event) => {
    const feature = map.queryRenderedFeatures(event.point, { layers: ['team-clusters'] })[0];
    if (!feature) return;
    const source = map.getSource('team-users');
    source.getClusterExpansionZoom(Number(feature.properties.cluster_id))
      .then(async (zoom) => {
        if (state.map !== map) return;
        // A cluster may contain multiple people at the same rounded coordinate.
        if (zoom > teamClusterMaxZoom) {
          const members = await source.getClusterLeaves(Number(feature.properties.cluster_id), Number(feature.properties.point_count), 0);
          if (state.map === map) showMembers(map, members);
          return;
        }
        map.easeTo({ center: feature.geometry.coordinates, zoom });
      })
      .catch(() => {
        if (state.map === map && state.page === 'map') {
          notify('Не удалось приблизить эту часть карты.', 'error');
        }
      });
  });
  map.on('click', 'team-points', (event) => {
    if (event.features?.length) showMembers(map, event.features);
  });
}

function showMembers(map, features) {
  const list = document.createElement('div');
  list.className = 'map-members';
  for (const feature of features) list.append(memberPopupRow(feature.properties));
  new maplibregl.Popup({ closeButton: false, offset: 14, className: 'team-map-popup' })
    .setLngLat(features[0].geometry.coordinates)
    .setDOMContent(list)
    .addTo(map);
}

function memberPopupRow(user) {
  const popupContent = document.createElement('div');
  popupContent.className = 'map-popup';
  const fallback = document.createElement('span');
  fallback.className = 'map-popup-avatar map-popup-fallback';
  fallback.textContent = initials(user);
  const identity = document.createElement('div');
  const name = document.createElement('strong');
  name.textContent = `${user.first_name} ${user.last_name}`.trim();
  const role = document.createElement('small');
  role.textContent = user.place || 'Участник команды';
  identity.append(name, role);
  if (user.photo_url) {
    const image = document.createElement('img');
    image.className = 'map-popup-avatar';
    image.src = user.photo_url;
    image.alt = '';
    image.addEventListener('error', () => image.replaceWith(fallback), { once: true });
    popupContent.append(image, identity);
  } else {
    popupContent.append(fallback, identity);
  }
  return popupContent;
}

function fitTeamMap(map, features) {
  const bounds = new maplibregl.LngLatBounds();
  features.forEach(feature => bounds.extend(feature.geometry.coordinates));
  map.fitBounds(bounds, { padding: 48, maxZoom: 10, duration: 0 });
}
