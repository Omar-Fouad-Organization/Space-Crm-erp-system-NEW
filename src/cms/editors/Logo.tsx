// Reused from Premium-website @ 080ea485; original fields and editing logic retained.
// ERP-local presentation, capability controls, scoped API, and isolated previews; no website providers/CSS.
import { useEffect, useState } from "react";
import {CmsEditorFrame as AdminLayout} from "@/cms/context";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Label } from "@/components/ui/label";

import {useCmsClient,useCmsEditor,Button,CmsHtmlPreview} from "@/cms/context";
import {useAuth} from "@/contexts/AuthContext";
import { useToast } from "@/hooks/use-toast";
import { Upload, Image as ImageIcon, Check } from "lucide-react";

const AdminLogo = () => {
  const api=useCmsClient(); const {can}=useCmsEditor(); const {can:canPermission}=useAuth();
  const [logoUrl, setLogoUrl] = useState("");
  const [faviconUrl, setFaviconUrl] = useState("");
  const [loading, setLoading] = useState(true);
  const [uploadingLogo, setUploadingLogo] = useState(false);
  const [uploadingFavicon, setUploadingFavicon] = useState(false);
  const { toast } = useToast();

  useEffect(() => {
    loadLogos();
  }, []);

  const [existingKeys, setExistingKeys] = useState<string[]>([]);
  const [loadError, setLoadError] = useState('');
  const [logoStage, setLogoStage] = useState('');
  const [faviconStage, setFaviconStage] = useState('');
  const canReplace = (key: string) => !loadError && canPermission('media.upload') && can('publish') && can(existingKeys.includes(key) ? 'edit' : 'create');

  const loadLogos = async () => {
    const { data, error } = await api.from('site_settings').select('*').in('setting_key', ['logo_url', 'favicon_url']);
    if (error) {
      setLoadError(error.message);
      toast({title:'Could not load branding',description:error.message,variant:'destructive'});
    } else {
      setExistingKeys((data || []).map(item => item.setting_key));
      setLogoUrl(data?.find(item => item.setting_key === 'logo_url')?.setting_value || '');
      setFaviconUrl(data?.find(item => item.setting_key === 'favicon_url')?.setting_value || '');
      setLoadError('');
    }
    setLoading(false);
  };

  const verifyPublicImage = (url: string) => new Promise<void>((resolve,reject) => {
    const image = new Image();
    const done = (error?: Error) => { clearTimeout(timer); image.onload=null; image.onerror=null; error ? reject(error) : resolve(); };
    const timer = setTimeout(() => done(new Error('The uploaded image could not be confirmed at its public URL. No branding setting was saved.')),10000);
    image.onload = () => image.naturalWidth > 0 ? done() : done(new Error('The uploaded image could not be decoded.'));
    image.onerror = () => done(new Error('The image was uploaded but its public URL could not be loaded. No branding setting was saved.'));
    image.src = url;
  });

  const uploadBrandAsset = async (e: React.ChangeEvent<HTMLInputElement>, key: 'logo_url'|'favicon_url') => {
    const input = e.target, file = input.files?.[0];
    if (!file) return;
    const favicon = key === 'favicon_url', title = favicon ? 'Favicon' : 'Logo';
    const setBusy = favicon ? setUploadingFavicon : setUploadingLogo;
    const setStage = favicon ? setFaviconStage : setLogoStage;
    let uploaded = false, saveStarted = false;
    try {
      if (!canReplace(key)) throw new Error('Replacing this asset requires media upload, branding editing and publication permissions.');
      if (!['image/jpeg','image/png','image/webp','image/gif','image/x-icon','image/vnd.microsoft.icon'].includes(file.type)) throw new Error('Use PNG, JPG, WebP, GIF or ICO. SVG and executable files are not supported.');
      if (file.size > (favicon ? 1 : 5) * 1024 * 1024) throw new Error(`${title} must be smaller than ${favicon ? 1 : 5} MB.`);
      setBusy(true); setStage('Uploading…');
      const path = `${key}-${Date.now()}.${file.name.split('.').pop()}`;
      const result = await api.storage.from('premium_logos').upload(path,file);
      if (result.error) throw result.error;
      uploaded = true;
      const publicUrl = api.storage.from('premium_logos').getPublicUrl(path).data.publicUrl;
      setStage('Checking image…');
      await verifyPublicImage(publicUrl);
      setStage('Saving…');
      saveStarted = true;
      const saved = await api.from('site_settings').upsert({setting_key:key,setting_value:publicUrl,...(!existingKeys.includes(key) ? {category:'branding',setting_type:'image'} : {})},{onConflict:'setting_key'});
      if (saved.error) throw saved.error;
      setStage('Confirming…');
      const confirmed = await api.from('site_settings').select('*').eq('setting_key',key).single();
      if (confirmed.error) throw confirmed.error;
      if (confirmed.data?.setting_value !== publicUrl) throw new Error('The saved branding value could not be confirmed. Reload the editor before another change.');
      if (favicon) setFaviconUrl(confirmed.data.setting_value); else setLogoUrl(confirmed.data.setting_value);
      setExistingKeys(keys => keys.includes(key) ? keys : [...keys,key]);
      toast({title:'Saved',description:`${title} uploaded, publicly readable and confirmed in the CMS. Refresh the public website to see the change.`});
    } catch (error: unknown) {
      if (saveStarted) setLoadError('The branding save could not be confirmed. Reload to read its current value');
      const message = (error as {message?:string}).message || `Failed to save ${title.toLowerCase()}.`;
      toast({title:`${title} not confirmed`,description:(uploaded ? 'Image upload succeeded; the branding update was not confirmed. ' : '')+message,variant:'destructive'});
    } finally {
      setBusy(false); setStage(''); input.value='';
    }
  };
  const handleLogoUpload = (event: React.ChangeEvent<HTMLInputElement>) => uploadBrandAsset(event,'logo_url');
  const handleFaviconUpload = (event: React.ChangeEvent<HTMLInputElement>) => uploadBrandAsset(event,'favicon_url');


  if (loading) {
    return (
      <AdminLayout>
        <div className="flex items-center justify-center h-64">
          <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-primary"></div>
        </div>
      </AdminLayout>
    );
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <div>
          <h2 className="text-2xl font-semibold text-crm-primary-text">Logo & Branding</h2>
          <p className="text-muted-foreground mt-2">
            Upload and manage your website logo and favicon
          </p>
        </div>

        {loadError && <p role="alert" className="text-destructive">{loadError}. Reload the editor before changing branding.</p>}
        {/* Main Logo Upload */}
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              <ImageIcon className="h-5 w-5" />
              Main Logo
            </CardTitle>
          </CardHeader>
          <CardContent className="space-y-6">
            <div className="space-y-4">
              <Label>Upload Logo</Label>
              <p className="text-sm text-muted-foreground">
                Upload your logo image (PNG, JPG, GIF, ICO, or WebP). Recommended size: 400x100px. Max file size: 5MB.
              </p>

              <div className="flex items-center gap-4">
                <input
                  type="file"
                  id="logo-upload"
                  accept="image/*"
                  onChange={handleLogoUpload}
                  className="hidden" disabled={!canReplace('logo_url')||uploadingLogo}
                />
                <Button
                  onClick={() => document.getElementById("logo-upload")?.click()}
                  disabled={uploadingLogo||!canReplace('logo_url')} cmsAction="upload"
                >
                  <Upload className="h-4 w-4 mr-2" />
                  {uploadingLogo ? logoStage : "Upload Logo"}
                </Button>
                {logoUrl && (
                  <div className="flex items-center gap-2 text-sm text-green-600">
                    <Check className="h-4 w-4" />
                    Saved logo
                  </div>
                )}
              </div>

              {/* Logo Preview */}
              {logoUrl && (
                <div className="space-y-2">
                  <Label>Current Logo Preview</Label>
                  <div className="p-6 bg-muted rounded-lg">
                    <img
                      src={logoUrl}
                      alt="Logo Preview"
                      className="h-16 w-auto object-contain max-w-full"
                    />
                  </div>
                  <div className="p-6 bg-gray-900 rounded-lg">
                    <img
                      src={logoUrl}
                      alt="Logo Preview on Dark"
                      className="h-16 w-auto object-contain max-w-full"
                    />
                  </div>
                </div>
              )}
            </div>
          </CardContent>
        </Card>

        {/* Favicon Upload */}
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              <ImageIcon className="h-5 w-5" />
              Favicon
            </CardTitle>
          </CardHeader>
          <CardContent className="space-y-6">
            <div className="space-y-4">
              <Label>Upload Favicon</Label>
              <p className="text-sm text-muted-foreground">
                Upload your favicon (the small icon that appears in browser tabs). Recommended size: 32x32px or 64x64px. Max file size: 1MB.
              </p>

              <div className="flex items-center gap-4">
                <input
                  type="file"
                  id="favicon-upload"
                  accept="image/*"
                  onChange={handleFaviconUpload}
                  className="hidden" disabled={!canReplace('favicon_url')||uploadingFavicon}
                />
                <Button
                  onClick={() => document.getElementById("favicon-upload")?.click()}
                  disabled={uploadingFavicon||!canReplace('favicon_url')} cmsAction="upload"
                >
                  <Upload className="h-4 w-4 mr-2" />
                  {uploadingFavicon ? faviconStage : "Upload Favicon"}
                </Button>
                {faviconUrl && (
                  <div className="flex items-center gap-2 text-sm text-green-600">
                    <Check className="h-4 w-4" />
                    Saved favicon
                  </div>
                )}
              </div>

              {/* Favicon Preview */}
              {faviconUrl && (
                <div className="space-y-2">
                  <Label>Current Favicon Preview</Label>
                  <div className="flex items-center gap-4">
                    <div className="p-4 bg-muted rounded-lg">
                      <img
                        src={faviconUrl}
                        alt="Favicon Preview"
                        className="h-8 w-8 object-contain"
                      />
                    </div>
                    <div className="p-4 bg-gray-900 rounded-lg">
                      <img
                        src={faviconUrl}
                        alt="Favicon Preview on Dark"
                        className="h-8 w-8 object-contain"
                      />
                    </div>
                    <div className="text-sm text-muted-foreground">
                      <p>Preview at actual size (32x32px)</p>
                    </div>
                  </div>
                </div>
              )}
            </div>
          </CardContent>
        </Card>

        {/* Usage Guidelines */}
        <Card className="border-blue-200 bg-blue-50">
          <CardContent className="p-6">
            <h3 className="font-semibold mb-3 text-blue-900">Logo Usage Guidelines</h3>
            <ul className="space-y-2 text-sm text-blue-800">
              <li>• Logo appears in the header (top navigation) and footer of all pages</li>
              <li>• Recommended logo format: PNG with transparent background or WebP</li>
              <li>• Logo should be horizontal/landscape orientation for best results</li>
              <li>• Favicon appears in browser tabs and bookmarks</li>
              <li>• Favicon should be square (1:1 ratio) for best results</li>
              <li>• Changes take effect immediately after upload</li>
            </ul>
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
};

export default AdminLogo;
