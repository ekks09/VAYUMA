(() => {
  const $ = id => document.getElementById(id);
  const status = $('status'), matches = $('matches');
  let requestNumber = 0;
  let forecastPlace = null;

  function clearWeather(message) {
    ['temperature', 'humidity', 'rainfall', 'wind'].forEach(id => $(id).textContent = '—');
    $('condition').textContent = 'Weather unavailable';
    $('forecast').replaceChildren();
    $('farmingAdvice').textContent = 'No current forecast is available; do not rely on previous values.';
    $('climateWarnings').replaceChildren();
    status.textContent = message;
  }

  function hideSavePlace() {
    forecastPlace = null;
    $('saveWeatherPlace').hidden = true;
    $('saveWeatherPlaceStatus').textContent = '';
    $('saveWeatherPlaceButton').disabled = false;
  }

  const format = (value, unit) => typeof value === 'number' && Number.isFinite(value) ? `${value}${unit}` : 'Unavailable';

  async function getForecast(lat, lon, label, place) {
    const request = ++requestNumber;
    forecastPlace = { latitude: lat, longitude: lon, ...place };
    $('saveWeatherPlace').hidden = true;
    $('saveWeatherPlaceStatus').textContent = '';
    $('saveWeatherPlaceButton').disabled = false;
    clearWeather('Loading forecast…');
    try {
      const params = new URLSearchParams({
        mode: 'forecast', lat: String(lat), lon: String(lon),
        remember: $('keepForecast').checked ? '1' : '0'
      });
      const response = await fetch('get_climate.php?' + params, { cache: 'no-store', credentials: 'same-origin' });
      const data = await response.json();
      if (request !== requestNumber) return;
      if (!response.ok || !data.success) throw new Error(data.message || 'Weather unavailable.');

      $('temperature').textContent = format(data.current.temperature, ' °C');
      $('humidity').textContent = format(data.current.humidity, '%');
      $('rainfall').textContent = format(data.current.rainfall, ' mm');
      $('wind').textContent = format(data.current.wind, ' km/h');
      $('condition').textContent = data.current.condition;
      status.textContent = `${label} (${Number(lat).toFixed(3)}, ${Number(lon).toFixed(3)}). ${data.source}. Model time: ${data.forecast_time} ${data.timezone}. Retrieved: ${data.retrieved_at}.`;
      $('farmingAdvice').textContent = 'Check soil moisture and the forecast before irrigating. Consider postponing spraying if rain or strong wind is expected; always follow the product label and local expert advice.';
      data.forecast.forEach(day => {
        const row = document.createElement('div');
        row.className = 'forecast-day';
        row.textContent = `${day.date}: ${day.condition}; ${format(day.min, ' °C')} – ${format(day.max, ' °C')}; forecast rain ${format(day.rainfall, ' mm/day')}; chance ${format(day.rain_probability, '%')}; maximum wind ${format(day.max_wind, ' km/h')}.`;
        $('forecast').append(row);
      });
      const warnings = [];
      if (data.forecast.some(day => typeof day.max === 'number' && day.max >= 32)) warnings.push('Heat indicator: a forecast maximum is at least 32 °C; watch for crop and livestock heat stress.');
      if (data.forecast.some(day => typeof day.rainfall === 'number' && day.rainfall >= 25)) warnings.push('Heavy-rain indicator: at least 25 mm is forecast in a day; monitor drainage and official alerts.');
      if (data.forecast.some(day => typeof day.max_wind === 'number' && day.max_wind >= 40)) warnings.push('Strong-wind indicator: at least 40 km/h is forecast; check local conditions before spraying.');
      warnings.forEach(message => { const item = document.createElement('li'); item.textContent = message; $('climateWarnings').append(item); });
      $('saveWeatherPlace').hidden = false;
    } catch (error) {
      if (request === requestNumber) {
        hideSavePlace();
        clearWeather(error.message || 'Weather unavailable.');
      }
    }
  }

  $('climateForm').addEventListener('submit', async event => {
    event.preventDefault();
    const request = ++requestNumber;
    hideSavePlace();
    $('matchArea').hidden = true;
    clearWeather('Finding matching places…');
    try {
      const params = new URLSearchParams({ mode: 'search', location: $('location').value.trim(), county: $('county').value.trim() });
      const response = await fetch('get_climate.php?' + params, { cache: 'no-store', credentials: 'same-origin' });
      const data = await response.json();
      if (request !== requestNumber) return;
      if (!response.ok || !data.success) throw new Error(data.message || 'Location search unavailable.');
      matches.replaceChildren();
      if (!data.matches.length) { status.textContent = 'No matching place found. Try a nearby town or remove the county filter.'; return; }
      data.matches.forEach(place => {
        const option = document.createElement('option');
        option.value = JSON.stringify(place);
        option.textContent = [place.name, place.county, place.country].filter(Boolean).join(', ');
        matches.append(option);
      });
      $('matchArea').hidden = false;
      status.textContent = 'Choose the correct matching place before loading the forecast.';
    } catch (error) {
      if (request === requestNumber) clearWeather(error.message || 'Location search unavailable.');
    }
  });

  $('showForecast').addEventListener('click', () => {
    try {
      const place = JSON.parse(matches.value);
      getForecast(place.latitude, place.longitude, matches.selectedOptions[0].textContent, {
        kind: 'place', label: place.name, county: place.county || ''
      });
    } catch (_) { clearWeather('Choose a location first.'); }
  });
  matches.addEventListener('change', hideSavePlace);

  $('useGps').addEventListener('click', () => {
    hideSavePlace();
    if (!navigator.geolocation) { clearWeather('GPS is not available on this device.'); return; }
    const request = ++requestNumber;
    status.textContent = 'Waiting for permission to use your location…';
    navigator.geolocation.getCurrentPosition(position => {
      if (request === requestNumber) {
        const { latitude, longitude } = position.coords;
        getForecast(latitude, longitude, 'Phone GPS location', { kind: 'here' });
      }
    }, () => {
      if (request === requestNumber) clearWeather('GPS was not available or permission was denied. Search for a place instead.');
    }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 });
  });

  $('saveWeatherPlaceButton').addEventListener('click', async () => {
    if (!forecastPlace) return;
    const button = $('saveWeatherPlaceButton');
    const message = $('saveWeatherPlaceStatus');
    button.disabled = true;
    message.textContent = 'Saving weather location…';
    const body = new FormData();
    body.append('csrf_token', $('climateForm').querySelector('[name="csrf_token"]').value);
    body.append('action', forecastPlace.kind === 'here' ? 'here' : 'create');
    body.append('latitude', String(forecastPlace.latitude));
    body.append('longitude', String(forecastPlace.longitude));
    if (forecastPlace.kind !== 'here') {
      body.append('label', forecastPlace.label || 'Farm weather location');
      body.append('county', forecastPlace.county || '');
    }
    try {
      const response = await fetch('api/weather_locations.php', { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' });
      const data = await response.json();
      if (!response.ok || !data.ok) throw new Error(data.error || 'The weather location could not be saved.');
      if (forecastPlace.kind !== 'here') {
        const primaryBody = new FormData();
        primaryBody.append('csrf_token', $('climateForm').querySelector('[name="csrf_token"]').value);
        primaryBody.append('action', 'set_primary');
        primaryBody.append('id', String(data.id));
        const primaryResponse = await fetch('api/weather_locations.php', { method: 'POST', body: primaryBody, credentials: 'same-origin', cache: 'no-store' });
        const primaryData = await primaryResponse.json();
        if (!primaryResponse.ok || !primaryData.ok) throw new Error(primaryData.error || 'Saved, but could not make it the active weather location.');
      }
      message.textContent = 'Saved as your active location in My Weather.';
    } catch (error) {
      button.disabled = false;
      message.textContent = error.message || 'The weather location could not be saved.';
    }
  });
})();
