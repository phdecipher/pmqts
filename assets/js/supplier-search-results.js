(() => {
  const appendInline = (container, text) => {
    const pattern = /(\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)|\*\*([^*\n]+)\*\*|__([^_\n]+)__|`([^`\n]+)`|(?<!\*)\*([^*\n]+)\*(?!\*))/g;
    let position = 0;
    for (const match of text.matchAll(pattern)) {
      container.append(document.createTextNode(text.slice(position, match.index)));
      let element;
      if (match[2]) {
        try {
          const url = new URL(match[3]);
          if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) throw new Error('Invalid URL');
          element = document.createElement('a');
          element.href = url.href;
          element.target = '_blank';
          element.rel = 'noopener noreferrer';
          element.textContent = match[2];
        } catch {
          element = document.createTextNode(match[0]);
        }
      } else {
        element = document.createElement(match[4] || match[5] ? 'strong' : match[6] ? 'code' : 'em');
        element.textContent = match[4] || match[5] || match[6] || match[7];
      }
      container.append(element);
      position = match.index + match[0].length;
    }
    container.append(document.createTextNode(text.slice(position)));
  };

  const tableCells = (line) => {
    const trimmed = line.trim().replace(/^\|/, '').replace(/\|$/, '');
    return trimmed.split(/(?<!\\)\|/).map((cell) => cell.trim().replace(/\\\|/g, '|'));
  };
  const isTableSeparator = (line) => {
    const cells = tableCells(line);
    return line.includes('|') && cells.length > 0 && cells.every((cell) => /^:?-{3,}:?$/.test(cell));
  };
  const isList = (line) => /^\s*(?:[-*+]|\d+[.)])\s+/.test(line);
  const isHeading = (line) => /^\s{0,3}#{1,6}\s+/.test(line);
  const isFence = (line) => /^\s*```/.test(line);
  const isQuote = (line) => /^\s{0,3}>\s?/.test(line);
  const isRule = (line) => /^\s*(?:[-*_]\s*){3,}$/.test(line);

  const renderMarkdown = (container) => {
    const lines = container.textContent.replace(/\r\n?/g, '\n').split('\n');
    const result = document.createDocumentFragment();
    let i = 0;
    while (i < lines.length) {
      const line = lines[i];
      if (!line.trim()) {
        i++;
      } else if (isFence(line)) {
        const code = [];
        i++;
        while (i < lines.length && !isFence(lines[i])) code.push(lines[i++]);
        if (i < lines.length) i++;
        const pre = document.createElement('pre');
        const element = document.createElement('code');
        element.textContent = code.join('\n');
        pre.append(element);
        result.append(pre);
      } else if (i + 1 < lines.length && line.includes('|') && isTableSeparator(lines[i + 1])) {
        const headers = tableCells(line);
        const wrapper = document.createElement('div');
        wrapper.className = 'supplier-result-table';
        const table = document.createElement('table');
        const head = document.createElement('thead');
        const row = document.createElement('tr');
        headers.forEach((text) => {
          const cell = document.createElement('th');
          cell.scope = 'col';
          appendInline(cell, text);
          row.append(cell);
        });
        head.append(row);
        table.append(head);
        const body = document.createElement('tbody');
        i += 2;
        while (i < lines.length && lines[i].trim() && lines[i].includes('|')) {
          const cells = tableCells(lines[i++]);
          const bodyRow = document.createElement('tr');
          for (let j = 0; j < Math.max(headers.length, cells.length); j++) {
            const cell = document.createElement('td');
            appendInline(cell, cells[j] || '');
            bodyRow.append(cell);
          }
          body.append(bodyRow);
        }
        table.append(body);
        wrapper.append(table);
        result.append(wrapper);
      } else if (isHeading(line)) {
        const match = line.match(/^\s{0,3}(#{1,6})\s+(.+?)\s*#*\s*$/);
        const heading = document.createElement('h' + Math.min(match[1].length + 2, 6));
        appendInline(heading, match[2]);
        result.append(heading);
        i++;
      } else if (isRule(line)) {
        result.append(document.createElement('hr'));
        i++;
      } else if (isList(line)) {
        const ordered = /^\s*\d+[.)]\s+/.test(line);
        const list = document.createElement(ordered ? 'ol' : 'ul');
        while (i < lines.length && isList(lines[i]) && /^\s*\d+[.)]\s+/.test(lines[i]) === ordered) {
          const item = document.createElement('li');
          appendInline(item, lines[i].replace(/^\s*(?:[-*+]|\d+[.)])\s+/, ''));
          list.append(item);
          i++;
        }
        result.append(list);
      } else if (isQuote(line)) {
        const quote = document.createElement('blockquote');
        const parts = [];
        while (i < lines.length && isQuote(lines[i])) parts.push(lines[i++].replace(/^\s{0,3}>\s?/, ''));
        appendInline(quote, parts.join(' '));
        result.append(quote);
      } else {
        const paragraph = document.createElement('p');
        const parts = [lines[i++]];
        while (i < lines.length && lines[i].trim() && !isHeading(lines[i]) && !isList(lines[i])
          && !isFence(lines[i]) && !isQuote(lines[i]) && !isRule(lines[i])
          && !(i + 1 < lines.length && lines[i].includes('|') && isTableSeparator(lines[i + 1]))) {
          parts.push(lines[i++]);
        }
        parts.forEach((part, index) => {
          if (index) paragraph.append(document.createElement('br'));
          appendInline(paragraph, part);
        });
        result.append(paragraph);
      }
    }
    container.replaceChildren(result);
  };

  document.querySelectorAll('.supplier-result-markdown').forEach(renderMarkdown);
  document.querySelectorAll('.supplier-external-image').forEach((image) => {
    const updateImageState = () => {
      if (!image.complete) return;
      if (image.naturalWidth > 0) {
        image.parentElement.classList.add('image-loaded');
      } else {
        const message = image.parentElement.querySelector('.supplier-image-message');
        if (message) message.textContent = 'Product image could not be loaded';
        image.parentElement.title = 'Image could not be loaded';
      }
    };
    image.addEventListener('load', updateImageState);
    image.addEventListener('error', updateImageState);
    updateImageState();
  });
})();
