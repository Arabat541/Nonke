// Photos prises au téléphone : réduites avant l'envoi (une photo de 6 Mo en fait 300 Ko, le texte reste lisible).
const MAX_SIDE = 1800;

export async function shrinkPhoto(file) {
    try {
        const image = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const ratio = Math.min(1, MAX_SIDE / Math.max(image.width, image.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(image.width * ratio);
        canvas.height = Math.round(image.height * ratio);
        canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((resolve) => { canvas.toBlob(resolve, 'image/jpeg', 0.8); });
        return blob && blob.size < file.size ? new File([blob], 'photo.jpg', { type: 'image/jpeg' }) : file;
    } catch (e) {
        return file; // format que le navigateur ne lit pas : le serveur tranchera
    }
}

// Remplace les fichiers d'un champ par leur version réduite.
export async function shrinkInput(input) {
    const files = new DataTransfer();
    for (const file of input.files) files.items.add(await shrinkPhoto(file));
    input.files = files.files;
    return input.files.length;
}
